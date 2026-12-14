<?php
/**
 * Plugin Name:       MT Telegram
 * Plugin URI:        https://github.com/MasterTutoriales/mt-plugins
 * Description:       Publica cada entrada nueva en el canal de Telegram de MasterTutoriales en cuanto sale (también las programadas) y prepara el texto para el canal de WhatsApp, listo para copiar. El token del bot se guarda cifrado y nunca se muestra.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Angel I. Matos Rivas
 * Author URI:        https://mastertutoriales.com/
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Update URI:        false
 *
 * Cómo funciona:
 *  1. Cuando una entrada pasa a «Publicada» (a mano o programada), se programa un envío
 *     unos segundos después, para que WordPress termine de guardar imagen, extracto y casillas.
 *  2. El envío usa la API oficial de bots de Telegram (sendMessage) con el canal configurado.
 *     Telegram crea la vista previa con la imagen destacada a partir de la URL.
 *  3. WhatsApp no tiene API oficial para publicar en canales: en el editor aparece el texto
 *     listo para copiar y, si quieres, el bot te lo manda también por privado.
 *
 * SPDX-FileCopyrightText: 2026 Angel I. Matos Rivas <https://mastertutoriales.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * MT Telegram - Publicación automática en el canal de Telegram de MasterTutoriales
 * Copyright (C) 2026 Angel I. Matos Rivas <https://mastertutoriales.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const MT_TG_VERSION     = '1.0.0';
const MT_TG_OPCION      = 'mt_telegram_ajustes';   // Ajustes (sin secretos).
const MT_TG_TOKEN       = 'mt_telegram_token';     // Token del bot, cifrado. Autoload = no.
const MT_TG_PRIVADO     = 'mt_telegram_privado';   // Chat privado para la copia de WhatsApp. Autoload = no.
const MT_TG_REGISTRO    = 'mt_telegram_registro';  // Últimos envíos (sin token). Autoload = no.
const MT_TG_CIFRADO     = 'mttg1:';                // Prefijo de los valores cifrados.
const MT_TG_EVENTO      = 'mt_telegram_enviar';    // Evento de WP-Cron: un envío por entrada.
const MT_TG_META_ENVIO  = '_mt_telegram_enviado';  // [ 't' => hora, 'id' => message_id ]
const MT_TG_META_NO     = '_mt_telegram_no';       // 1 = no publicar esta entrada en Telegram.
const MT_TG_API         = 'https://api.telegram.org/bot'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- API oficial de bots de Telegram (ver readme, External services).
const MT_TG_PATRON_TOKEN = '/^\d{5,16}:[A-Za-z0-9_-]{30,64}$/';
const MT_TG_PATRON_CANAL = '/^(@[A-Za-z][A-Za-z0-9_]{4,31}|-100\d{5,20})$/';
const MT_TG_MAX_REGISTRO = 20;

/* -------------------------------------------------------------------------
 * Ajustes
 * ---------------------------------------------------------------------- */

/** Ajustes por defecto. */
function mt_tg_defecto() {
	return array(
		'activo'       => 0,
		'canal'        => '',
		'tipos'        => array( 'post' ),
		'excluir_cats' => array(),
		'plantilla_tg' => "{titulo}\n\n{extracto}\n\n👉 {url}",
		'plantilla_wa' => "*{titulo}*\n\n{extracto}\n\n👉 {url}",
		'vista_previa' => 1,
		'silencioso'   => 0,
		'retraso'      => 30,
		'borrar_datos' => 0,
	);
}

/** Ajustes guardados, completados con los valores por defecto. */
function mt_tg_ajustes() {
	$guardado = get_option( MT_TG_OPCION, array() );
	return array_merge( mt_tg_defecto(), is_array( $guardado ) ? $guardado : array() );
}

/**
 * Sanea los ajustes (formulario e importación).
 *
 * @param mixed $e Datos recibidos.
 * @return array
 */
function mt_tg_sanear( $e ) {
	$e   = is_array( $e ) ? $e : array();
	$d   = mt_tg_defecto();
	$ant = mt_tg_ajustes();
	$s   = array();

	foreach ( array( 'activo', 'vista_previa', 'silencioso', 'borrar_datos' ) as $c ) {
		$s[ $c ] = empty( $e[ $c ] ) ? 0 : 1;
	}

	$canal = isset( $e['canal'] ) && is_scalar( $e['canal'] ) ? trim( (string) $e['canal'] ) : '';
	if ( '' !== $canal && 0 === strpos( $canal, 'https://t.me/' ) ) {
		$canal = '@' . trim( substr( $canal, strlen( 'https://t.me/' ) ), '/' );
	}
	if ( '' === $canal || preg_match( MT_TG_PATRON_CANAL, $canal ) ) {
		$s['canal'] = $canal;
	} else {
		$s['canal'] = $ant['canal'];
		add_settings_error( MT_TG_OPCION, 'canal', 'El canal debe ser @nombre_del_canal o un ID que empiece por -100. No se ha cambiado.' );
	}

	$tipos_validos = get_post_types( array( 'public' => true ), 'names' );
	$tipos         = isset( $e['tipos'] ) && is_array( $e['tipos'] ) ? array_map( 'sanitize_key', $e['tipos'] ) : array();
	$s['tipos']    = array_values( array_diff( array_intersect( $tipos, (array) $tipos_validos ), array( 'attachment' ) ) );

	$cats              = isset( $e['excluir_cats'] ) && is_array( $e['excluir_cats'] ) ? array_map( 'absint', $e['excluir_cats'] ) : array();
	$s['excluir_cats'] = array_values( array_unique( array_filter( $cats ) ) );

	foreach ( array( 'plantilla_tg', 'plantilla_wa' ) as $c ) {
		$t = isset( $e[ $c ] ) && is_scalar( $e[ $c ] ) ? sanitize_textarea_field( (string) $e[ $c ] ) : '';
		if ( '' === trim( $t ) || false === strpos( $t, '{url}' ) ) {
			$t = $d[ $c ];
			if ( isset( $e[ $c ] ) && '' !== trim( (string) $e[ $c ] ) ) {
				add_settings_error( MT_TG_OPCION, $c, 'Cada plantilla tiene que incluir {url}: se ha restablecido la predeterminada.' );
			}
		}
		$s[ $c ] = mb_substr( $t, 0, 1000 );
	}

	$retraso      = isset( $e['retraso'] ) ? (int) $e['retraso'] : $d['retraso'];
	$s['retraso'] = max( 10, min( 600, $retraso ) );

	return $s;
}

/* -------------------------------------------------------------------------
 * Cifrado del token (libsodium; clave derivada de las claves de wp-config.php)
 *
 * Protege si sale solo la base de datos (copia, exportación, lectura SQL);
 * no protege frente a quien tenga a la vez los archivos y la base de datos.
 * Si la constante MT_TELEGRAM_TOKEN está definida en wp-config.php, se usa esa
 * y no se guarda nada en la base de datos.
 * ---------------------------------------------------------------------- */

/** Clave de 32 bytes para este plugin. */
function mt_tg_clave_cifrado() {
	return hash_hkdf( 'sha256', wp_salt( 'auth' ) . '|' . wp_salt( 'secure_auth' ), SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'mt-telegram|token|v1' );
}

/** Cifra un texto. Cadena vacía si no se puede (nunca se guarda en claro). */
function mt_tg_cifrar( $texto ) {
	$texto = (string) $texto;
	if ( '' === $texto ) {
		return '';
	}
	try {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return MT_TG_CIFRADO . base64_encode( $nonce . sodium_crypto_secretbox( $texto, $nonce, mt_tg_clave_cifrado() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Formato de almacenamiento, no ofuscación.
	} catch ( Exception $ex ) {
		return '';
	}
}

/** Descifra. Null si no tiene el formato del plugin o no se puede descifrar. */
function mt_tg_descifrar( $valor ) {
	$valor = (string) $valor;
	if ( 0 !== strpos( $valor, MT_TG_CIFRADO ) ) {
		return null;
	}
	$raw = base64_decode( substr( $valor, strlen( MT_TG_CIFRADO ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Formato de almacenamiento, no ofuscación.
	if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
		return null;
	}
	try {
		$plano = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), mt_tg_clave_cifrado() );
	} catch ( Exception $ex ) {
		return null;
	}
	return false === $plano ? null : $plano;
}

/** ¿El token viene de wp-config.php? */
function mt_tg_token_en_config() {
	return defined( 'MT_TELEGRAM_TOKEN' ) && is_string( MT_TELEGRAM_TOKEN ) && preg_match( MT_TG_PATRON_TOKEN, MT_TELEGRAM_TOKEN );
}

/** Token en claro, solo en memoria y solo para enviar. '' si no hay o no se puede leer. */
function mt_tg_token() {
	if ( mt_tg_token_en_config() ) {
		return (string) MT_TELEGRAM_TOKEN;
	}
	$plano = mt_tg_descifrar( (string) get_option( MT_TG_TOKEN, '' ) );
	return ( null !== $plano && preg_match( MT_TG_PATRON_TOKEN, $plano ) ) ? $plano : '';
}

/** Estado del token para la pantalla: 'config', 'ok', 'ilegible' o 'no'. */
function mt_tg_estado_token() {
	if ( mt_tg_token_en_config() ) {
		return 'config';
	}
	$guardado = (string) get_option( MT_TG_TOKEN, '' );
	if ( '' === $guardado ) {
		return 'no';
	}
	return '' !== mt_tg_token() ? 'ok' : 'ilegible';
}

/**
 * Sanea el token del formulario: vacío conserva el guardado, válido se guarda cifrado.
 *
 * @param mixed $valor Valor recibido.
 * @return string Valor cifrado que se guarda.
 */
function mt_tg_sanear_token( $valor ) {
	$ant = (string) get_option( MT_TG_TOKEN, '' );
	if ( is_string( $valor ) && 0 === strpos( $valor, MT_TG_CIFRADO ) ) {
		return null !== mt_tg_descifrar( $valor ) ? $valor : $ant; // Ya cifrado (add_option interno).
	}
	if ( ! empty( $_POST['mt_telegram_token_borrar'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- options.php ya ha comprobado el nonce.
		return '';
	}
	$valor = trim( (string) $valor );
	if ( '' === $valor ) {
		return $ant;
	}
	if ( ! preg_match( MT_TG_PATRON_TOKEN, $valor ) ) {
		add_settings_error( MT_TG_OPCION, 'token', 'El token no tiene el formato de @BotFather (números:letras). No se ha cambiado.' );
		return $ant;
	}
	$cifrado = mt_tg_cifrar( $valor );
	if ( '' === $cifrado ) {
		add_settings_error( MT_TG_OPCION, 'token', 'No se ha podido cifrar el token: no se ha guardado.' );
		return $ant;
	}
	return $cifrado;
}

/** Chat privado para la copia de WhatsApp (ID numérico). No se exporta. */
function mt_tg_sanear_privado( $valor ) {
	$valor = trim( (string) $valor );
	if ( '' === $valor || preg_match( '/^\d{3,20}$/', $valor ) ) {
		return $valor;
	}
	add_settings_error( MT_TG_OPCION, 'privado', 'El chat privado debe ser tu ID numérico de Telegram. No se ha cambiado.' );
	return (string) get_option( MT_TG_PRIVADO, '' );
}

/* -------------------------------------------------------------------------
 * Activación
 * ---------------------------------------------------------------------- */

register_activation_hook(
	__FILE__,
	function () {
		add_option( MT_TG_OPCION, mt_tg_defecto() );
		add_option( MT_TG_TOKEN, '', '', false );
		add_option( MT_TG_PRIVADO, '', '', false );
		add_option( MT_TG_REGISTRO, array(), '', false );
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		wp_unschedule_hook( MT_TG_EVENTO );
	}
);

/* -------------------------------------------------------------------------
 * Mensajes
 * ---------------------------------------------------------------------- */

/** Extracto corto para el mensaje: descripción de Rank Math o extracto de WordPress. */
function mt_tg_extracto( $post ) {
	$texto = (string) get_post_meta( $post->ID, 'rank_math_description', true );
	if ( '' === trim( $texto ) || false !== strpos( $texto, '%' ) ) {
		$texto = has_excerpt( $post ) ? (string) $post->post_excerpt : (string) $post->post_content;
	}
	$texto = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( strip_shortcodes( $texto ) ) ) );
	if ( mb_strlen( $texto ) > 220 ) {
		$corte = mb_substr( $texto, 0, 220 );
		$sp    = mb_strrpos( $corte, ' ' );
		$texto = rtrim( mb_substr( $corte, 0, false !== $sp && $sp > 150 ? $sp : 220 ), ' ,.;:' ) . '…';
	}
	return $texto;
}

/** Valores de las variables de las plantillas. */
function mt_tg_variables( $post ) {
	$cats = get_the_category( $post->ID );
	return array(
		'{titulo}'    => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
		'{extracto}'  => mt_tg_extracto( $post ),
		'{url}'       => (string) get_permalink( $post ),
		'{categoria}' => $cats ? html_entity_decode( $cats[0]->name, ENT_QUOTES, 'UTF-8' ) : '',
		'{sitio}'     => html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ),
	);
}

/** Limpia líneas vacías repetidas que deja una variable sin valor. */
function mt_tg_ordenar_lineas( $texto ) {
	return trim( preg_replace( "/\n{3,}/", "\n\n", str_replace( "\r", '', $texto ) ) );
}

/** Texto para Telegram (HTML de Telegram: todo escapado, título en negrita). */
function mt_tg_texto_telegram( $post, $plantilla ) {
	$esc   = function ( $t ) {
		return htmlspecialchars( (string) $t, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' );
	};
	$texto = $esc( $plantilla );
	foreach ( mt_tg_variables( $post ) as $clave => $valor ) {
		$texto = str_replace( $clave, '{titulo}' === $clave ? '<b>' . $esc( $valor ) . '</b>' : $esc( $valor ), $texto );
	}
	return mb_substr( mt_tg_ordenar_lineas( $texto ), 0, 4000 );
}

/** Texto para WhatsApp (texto plano; *negrita* va en la plantilla). */
function mt_tg_texto_whatsapp( $post, $plantilla ) {
	return mt_tg_ordenar_lineas( strtr( $plantilla, mt_tg_variables( $post ) ) );
}

/* -------------------------------------------------------------------------
 * API de Telegram
 * ---------------------------------------------------------------------- */

/** Quita el token de cualquier texto que se vaya a guardar o mostrar. */
function mt_tg_ocultar( $texto, $token = '' ) {
	$texto = (string) $texto;
	if ( '' !== $token ) {
		$texto = str_replace( $token, '***', $texto );
	}
	return (string) preg_replace( '/\d{5,16}:[A-Za-z0-9_-]{30,64}/', '***', $texto );
}

/**
 * Llama a un método de la API de bots.
 *
 * @param string $metodo Método (sendMessage, getMe…).
 * @param array  $datos  Parámetros.
 * @return array{ok:bool,resultado:mixed,error:string}
 */
function mt_tg_api( $metodo, $datos = array() ) {
	$token = mt_tg_token();
	if ( '' === $token ) {
		return array(
			'ok'        => false,
			'resultado' => null,
			'error'     => 'No hay token válido.',
		);
	}
	$resp = wp_remote_post(
		MT_TG_API . $token . '/' . $metodo,
		array(
			'timeout'     => 15,
			'redirection' => 0,
			'headers'     => array( 'Content-Type' => 'application/json' ),
			'body'        => wp_json_encode( $datos ),
		)
	);
	if ( is_wp_error( $resp ) ) {
		return array(
			'ok'        => false,
			'resultado' => null,
			'error'     => mt_tg_ocultar( $resp->get_error_message(), $token ),
		);
	}
	$json = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
	if ( ! is_array( $json ) || empty( $json['ok'] ) ) {
		$desc = is_array( $json ) && isset( $json['description'] ) ? (string) $json['description'] : 'Respuesta no válida (HTTP ' . (int) wp_remote_retrieve_response_code( $resp ) . ').';
		return array(
			'ok'        => false,
			'resultado' => null,
			'error'     => mt_tg_ocultar( $desc, $token ),
		);
	}
	return array(
		'ok'        => true,
		'resultado' => isset( $json['result'] ) ? $json['result'] : null,
		'error'     => '',
	);
}

/** Envía un mensaje. */
function mt_tg_enviar_mensaje( $chat, $texto, $url = '', $html = true ) {
	$a     = mt_tg_ajustes();
	$datos = array(
		'chat_id'              => $chat,
		'text'                 => $texto,
		'disable_notification' => ! empty( $a['silencioso'] ),
	);
	if ( $html ) {
		$datos['parse_mode'] = 'HTML';
	}
	if ( '' !== $url && ! empty( $a['vista_previa'] ) ) {
		$datos['link_preview_options'] = array(
			'url'                => $url,
			'prefer_large_media' => true,
		);
	} else {
		$datos['link_preview_options'] = array( 'is_disabled' => true );
	}
	return mt_tg_api( 'sendMessage', $datos );
}

/** Añade una línea al registro (máximo MT_TG_MAX_REGISTRO). */
function mt_tg_registrar( $post_id, $ok, $texto ) {
	$reg = get_option( MT_TG_REGISTRO, array() );
	$reg = is_array( $reg ) ? $reg : array();
	array_unshift(
		$reg,
		array(
			't'  => time(),
			'id' => (int) $post_id,
			'ok' => $ok ? 1 : 0,
			'm'  => mb_substr( mt_tg_ocultar( $texto ), 0, 300 ),
		)
	);
	update_option( MT_TG_REGISTRO, array_slice( $reg, 0, MT_TG_MAX_REGISTRO ), false );
}

/* -------------------------------------------------------------------------
 * Publicación automática
 * ---------------------------------------------------------------------- */

/**
 * ¿Se puede publicar esta entrada? Devuelve '' si sí, o el motivo si no.
 *
 * @param WP_Post|int $post     Entrada.
 * @param bool        $reenviar Permitir aunque ya se haya enviado (envío manual).
 */
function mt_tg_motivo_no( $post, $reenviar = false ) {
	$post = get_post( $post );
	$a    = mt_tg_ajustes();
	if ( ! $post ) {
		return 'La entrada no existe.';
	}
	if ( empty( $a['activo'] ) ) {
		return 'La publicación automática está desactivada.';
	}
	if ( '' === mt_tg_token() || '' === $a['canal'] ) {
		return 'Falta el token o el canal.';
	}
	if ( 'publish' !== $post->post_status ) {
		return 'La entrada no está publicada.';
	}
	if ( '' !== $post->post_password ) {
		return 'La entrada está protegida con contraseña.';
	}
	if ( ! in_array( $post->post_type, (array) $a['tipos'], true ) ) {
		return 'Este tipo de contenido no se publica en Telegram.';
	}
	if ( $a['excluir_cats'] && has_category( $a['excluir_cats'], $post ) ) {
		return 'La entrada está en una categoría excluida.';
	}
	if ( get_post_meta( $post->ID, MT_TG_META_NO, true ) ) {
		return 'Marcada como «No publicar en Telegram».';
	}
	if ( ! $reenviar && get_post_meta( $post->ID, MT_TG_META_ENVIO, true ) ) {
		return 'Ya se ha publicado en Telegram.';
	}
	return '';
}

/** Al pasar a «Publicada»: programa el envío (una sola vez). */
function mt_tg_al_publicar( $nuevo, $antiguo, $post ) {
	if ( 'publish' !== $nuevo || 'publish' === $antiguo || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
		return;
	}
	$a = mt_tg_ajustes();
	if ( empty( $a['activo'] ) || ! in_array( $post->post_type, (array) $a['tipos'], true ) ) {
		return;
	}
	if ( false === wp_next_scheduled( MT_TG_EVENTO, array( (int) $post->ID ) ) ) {
		wp_schedule_single_event( time() + (int) $a['retraso'], MT_TG_EVENTO, array( (int) $post->ID ) );
	}
}
add_action( 'transition_post_status', 'mt_tg_al_publicar', 10, 3 );

/**
 * Envía una entrada al canal y, si está configurado, el texto de WhatsApp por privado.
 *
 * @param int  $post_id  Entrada.
 * @param bool $reenviar Envío manual desde el editor.
 * @return string '' si ha ido bien; si no, el motivo.
 */
function mt_tg_enviar_entrada( $post_id, $reenviar = false ) {
	$post   = get_post( $post_id );
	$motivo = mt_tg_motivo_no( $post, $reenviar );
	if ( '' !== $motivo ) {
		return $motivo;
	}
	$a    = mt_tg_ajustes();
	$url  = (string) get_permalink( $post );
	$resp = mt_tg_enviar_mensaje( $a['canal'], mt_tg_texto_telegram( $post, $a['plantilla_tg'] ), $url, true );
	if ( ! $resp['ok'] ) {
		mt_tg_registrar( $post->ID, false, $resp['error'] );
		return 'Telegram ha respondido: ' . $resp['error'];
	}
	$mid = is_array( $resp['resultado'] ) && isset( $resp['resultado']['message_id'] ) ? (int) $resp['resultado']['message_id'] : 0;
	update_post_meta(
		$post->ID,
		MT_TG_META_ENVIO,
		array(
			't'  => time(),
			'id' => $mid,
		)
	);
	mt_tg_registrar( $post->ID, true, 'Publicada en ' . $a['canal'] . ( $mid ? ' (mensaje ' . $mid . ')' : '' ) . '.' );

	$privado = (string) get_option( MT_TG_PRIVADO, '' );
	if ( '' !== $privado ) {
		$wa = mt_tg_enviar_mensaje( $privado, "Para el canal de WhatsApp:\n\n" . mt_tg_texto_whatsapp( $post, $a['plantilla_wa'] ), '', false );
		if ( ! $wa['ok'] ) {
			mt_tg_registrar( $post->ID, false, 'Copia privada para WhatsApp: ' . $wa['error'] );
		}
	}
	return '';
}
add_action(
	MT_TG_EVENTO,
	function ( $post_id ) {
		mt_tg_enviar_entrada( (int) $post_id );
	}
);

/* -------------------------------------------------------------------------
 * Caja en el editor: estado, «No publicar», texto de WhatsApp y envío manual
 * ---------------------------------------------------------------------- */

add_action(
	'add_meta_boxes',
	function () {
		foreach ( (array) mt_tg_ajustes()['tipos'] as $tipo ) {
			add_meta_box( 'mt-telegram', 'Telegram y WhatsApp', 'mt_tg_caja', $tipo, 'side', 'default' );
		}
	}
);

/** Contenido de la caja. */
function mt_tg_caja( $post ) {
	$a      = mt_tg_ajustes();
	$envio  = get_post_meta( $post->ID, MT_TG_META_ENVIO, true );
	$no     = (bool) get_post_meta( $post->ID, MT_TG_META_NO, true );
	$motivo = mt_tg_motivo_no( $post, true );
	wp_nonce_field( 'mt_tg_caja', 'mt_tg_caja_nonce' );
	?>
	<p>
		<?php if ( is_array( $envio ) && ! empty( $envio['t'] ) ) : ?>
			<strong>✓ Publicada en Telegram</strong> el <?php echo esc_html( wp_date( 'd/m/Y H:i', (int) $envio['t'] ) ); ?>.
		<?php elseif ( 'publish' === $post->post_status ) : ?>
			Aún no se ha publicado en Telegram.
		<?php else : ?>
			Se publicará en Telegram unos segundos después de publicar la entrada.
		<?php endif; ?>
	</p>
	<p><label><input type="checkbox" name="mt_tg_no" value="1" <?php checked( $no ); ?>> No publicar esta entrada en Telegram</label></p>
	<?php if ( 'publish' === $post->post_status ) : ?>
		<p><label for="mt-tg-wa"><strong>Mensaje para WhatsApp</strong></label></p>
		<textarea id="mt-tg-wa" readonly rows="7" style="width:100%;font-size:12px"><?php echo esc_textarea( mt_tg_texto_whatsapp( $post, $a['plantilla_wa'] ) ); ?></textarea>
		<p><button type="button" class="button" id="mt-tg-copiar">Copiar</button> <span id="mt-tg-copiado" aria-live="polite"></span></p>
		<p class="description">Pégalo en el canal de WhatsApp desde el móvil: WhatsApp crea la vista previa con la imagen.</p>
		<?php if ( '' === $motivo ) : ?>
			<p><a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=mt_tg_enviar_ahora&post=' . (int) $post->ID ), 'mt_tg_enviar_ahora_' . (int) $post->ID ) ); ?>" onclick="return confirm('<?php echo esc_js( is_array( $envio ) && ! empty( $envio['t'] ) ? '¿Publicarla otra vez en el canal de Telegram?' : '¿Publicarla ahora en el canal de Telegram?' ); ?>');"><?php echo esc_html( is_array( $envio ) && ! empty( $envio['t'] ) ? 'Publicar otra vez en Telegram' : 'Publicar ahora en Telegram' ); ?></a></p>
		<?php else : ?>
			<p class="description"><?php echo esc_html( $motivo ); ?></p>
		<?php endif; ?>
		<script>
		( function () {
			var b = document.getElementById( 'mt-tg-copiar' ), t = document.getElementById( 'mt-tg-wa' ), s = document.getElementById( 'mt-tg-copiado' );
			if ( ! b || ! t ) { return; }
			b.addEventListener( 'click', function () {
				var listo = function () { s.textContent = '¡Copiado!'; setTimeout( function () { s.textContent = ''; }, 2500 ); };
				if ( navigator.clipboard && window.isSecureContext ) {
					navigator.clipboard.writeText( t.value ).then( listo, function () { t.select(); document.execCommand( 'copy' ); listo(); } );
				} else {
					t.select(); document.execCommand( 'copy' ); listo();
				}
			} );
		} )();
		</script>
	<?php endif; ?>
	<?php
}

/** Guarda la casilla «No publicar». */
add_action(
	'save_post',
	function ( $post_id ) {
		if ( ! isset( $_POST['mt_tg_caja_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['mt_tg_caja_nonce'] ) ), 'mt_tg_caja' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( empty( $_POST['mt_tg_no'] ) ) {
			delete_post_meta( $post_id, MT_TG_META_NO );
		} else {
			update_post_meta( $post_id, MT_TG_META_NO, 1 );
		}
	}
);

/** Envío manual desde el editor. */
add_action(
	'admin_post_mt_tg_enviar_ahora',
	function () {
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- La acción del nonce incluye el ID: se comprueba en la línea siguiente.
		check_admin_referer( 'mt_tg_enviar_ahora_' . $post_id );
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) || ! current_user_can( 'publish_posts' ) ) {
			wp_die( 'No autorizado', 403 );
		}
		$error = mt_tg_enviar_entrada( $post_id, true );
		set_transient( 'mt_tg_aviso_' . get_current_user_id(), '' === $error ? array( 'success', 'Publicada en el canal de Telegram.' ) : array( 'error', $error ), 120 );
		wp_safe_redirect( get_edit_post_link( $post_id, 'url' ) );
		exit;
	}
);

add_action(
	'admin_notices',
	function () {
		$aviso = get_transient( 'mt_tg_aviso_' . get_current_user_id() );
		if ( is_array( $aviso ) && 2 === count( $aviso ) ) {
			delete_transient( 'mt_tg_aviso_' . get_current_user_id() );
			printf( '<div class="notice notice-%1$s is-dismissible"><p><strong>MT Telegram:</strong> %2$s</p></div>', 'success' === $aviso[0] ? 'success' : 'error', esc_html( $aviso[1] ) );
		}
	}
);

/* -------------------------------------------------------------------------
 * Pantalla de ajustes (Ajustes › MT Telegram)
 * ---------------------------------------------------------------------- */

add_action(
	'admin_init',
	function () {
		register_setting(
			'mt_telegram',
			MT_TG_OPCION,
			array(
				'type'              => 'array',
				'sanitize_callback' => 'mt_tg_sanear',
				'default'           => mt_tg_defecto(),
				'show_in_rest'      => false,
			)
		);
		register_setting(
			'mt_telegram',
			MT_TG_TOKEN,
			array(
				'type'              => 'string',
				'sanitize_callback' => 'mt_tg_sanear_token',
				'default'           => '',
				'show_in_rest'      => false,
			)
		);
		register_setting(
			'mt_telegram',
			MT_TG_PRIVADO,
			array(
				'type'              => 'string',
				'sanitize_callback' => 'mt_tg_sanear_privado',
				'default'           => '',
				'show_in_rest'      => false,
			)
		);
	}
);

add_action(
	'admin_menu',
	function () {
		add_options_page( 'MT Telegram', 'MT Telegram', 'manage_options', 'mt-telegram', 'mt_tg_pagina' );
	}
);

/** Comprobaciones desde la pantalla de ajustes: datos del bot y mensaje de prueba por privado. */
add_action(
	'admin_post_mt_tg_comprobar',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'No autorizado', 403 );
		}
		check_admin_referer( 'mt_tg_comprobar' );
		$prueba = ! empty( $_POST['prueba'] );
		if ( $prueba ) {
			$privado = (string) get_option( MT_TG_PRIVADO, '' );
			$r       = '' === $privado ? array(
				'ok'    => false,
				'error' => 'Primero guarda tu chat privado.',
			) : mt_tg_enviar_mensaje( $privado, 'Prueba de MT Telegram ✅ El bot funciona.', '', false );
			$aviso   = $r['ok'] ? array( 'success', 'Mensaje de prueba enviado a tu chat privado.' ) : array( 'error', 'No se ha podido enviar: ' . $r['error'] );
		} else {
			$r     = mt_tg_api( 'getMe' );
			$aviso = $r['ok'] && is_array( $r['resultado'] ) && isset( $r['resultado']['username'] )
				? array( 'success', 'Token correcto: el bot es @' . sanitize_text_field( (string) $r['resultado']['username'] ) . '. Recuerda añadirlo como administrador del canal con permiso para publicar.' )
				: array( 'error', 'Telegram no acepta el token: ' . $r['error'] );
		}
		set_transient( 'mt_tg_aviso_' . get_current_user_id(), $aviso, 120 );
		wp_safe_redirect( admin_url( 'options-general.php?page=mt-telegram' ) );
		exit;
	}
);

/** Pantalla de ajustes. */
function mt_tg_pagina() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$a      = mt_tg_ajustes();
	$estado = mt_tg_estado_token();
	$nombre = MT_TG_OPCION;
	$tipos  = get_post_types( array( 'public' => true ), 'objects' );
	$cats   = get_categories( array( 'hide_empty' => false ) );
	$reg    = get_option( MT_TG_REGISTRO, array() );
	?>
	<div class="wrap">
		<?php mt_tg_marca( 'MT Telegram ' . MT_TG_VERSION ); ?>
		<h1>MT Telegram</h1>
		<p>Publica cada entrada nueva en el canal de Telegram en cuanto sale (también las programadas). Las entradas que ya estaban publicadas no se envían solas: se pueden enviar a mano desde la caja «Telegram y WhatsApp» del editor.</p>
		<?php if ( 'ilegible' === $estado ) : ?>
			<div class="notice notice-error inline"><p><strong>No se puede leer el token guardado.</strong> Probablemente han cambiado las claves de seguridad de WordPress (wp-config.php). Vuelve a pegar el token: hasta entonces no se publica nada.</p></div>
		<?php endif; ?>
		<?php settings_errors( MT_TG_OPCION ); ?>
		<form method="post" action="options.php">
			<?php settings_fields( 'mt_telegram' ); ?>
			<table class="form-table">
				<tr>
					<th scope="row">Publicación automática</th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( $nombre ); ?>[activo]" value="1" <?php checked( 1, (int) $a['activo'] ); ?>> Publicar las entradas nuevas en el canal</label></td>
				</tr>
				<tr>
					<th scope="row"><label for="mt-tg-token">Token del bot</label></th>
					<td>
						<?php if ( 'config' === $estado ) : ?>
							<p><strong>✓ Se usa la constante MT_TELEGRAM_TOKEN de wp-config.php.</strong> No se guarda nada en la base de datos.</p>
						<?php else : ?>
							<input type="password" class="regular-text" id="mt-tg-token" name="<?php echo esc_attr( MT_TG_TOKEN ); ?>" value="" autocomplete="new-password" spellcheck="false">
							<p class="description">
								<?php echo esc_html( 'ok' === $estado ? '✓ Hay un token guardado (cifrado). Pega uno nuevo solo si quieres cambiarlo.' : 'Pega el token que te da @BotFather.' ); ?>
								Se guarda cifrado con las claves de seguridad de WordPress y nunca se muestra ni se exporta.
							</p>
							<?php if ( 'no' !== $estado ) : ?>
								<p><label><input type="checkbox" name="mt_telegram_token_borrar" value="1"> Borrar el token guardado</label></p>
							<?php endif; ?>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="mt-tg-canal">Canal</label></th>
					<td>
						<input type="text" class="regular-text code" id="mt-tg-canal" name="<?php echo esc_attr( $nombre ); ?>[canal]" value="<?php echo esc_attr( $a['canal'] ); ?>" placeholder="@mastertutoriales" spellcheck="false">
						<p class="description">@nombre del canal público (o su ID, que empieza por -100). El bot tiene que ser administrador del canal con el permiso «Publicar mensajes» y nada más.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="mt-tg-privado">Copia para WhatsApp por privado</label></th>
					<td>
						<input type="text" class="regular-text code" id="mt-tg-privado" name="<?php echo esc_attr( MT_TG_PRIVADO ); ?>" value="<?php echo esc_attr( (string) get_option( MT_TG_PRIVADO, '' ) ); ?>" inputmode="numeric" spellcheck="false">
						<p class="description">Opcional. Tu ID numérico de Telegram: el bot te manda el texto para el canal de WhatsApp, listo para copiar desde el móvil. Antes escribe /start al bot (los bots no pueden escribir a quien no les ha escrito). No se exporta.</p>
					</td>
				</tr>
				<tr>
					<th scope="row">Qué se publica</th>
					<td>
						<fieldset>
							<legend class="screen-reader-text">Tipos de contenido</legend>
							<?php foreach ( $tipos as $tipo ) : ?>
								<?php
								if ( 'attachment' === $tipo->name ) {
									continue;
								}
								?>
								<label style="margin-right:16px"><input type="checkbox" name="<?php echo esc_attr( $nombre ); ?>[tipos][]" value="<?php echo esc_attr( $tipo->name ); ?>" <?php checked( in_array( $tipo->name, (array) $a['tipos'], true ) ); ?>> <?php echo esc_html( $tipo->labels->name ); ?></label>
							<?php endforeach; ?>
						</fieldset>
						<?php if ( $cats ) : ?>
							<details style="margin-top:8px"><summary>Excluir categorías (<?php echo (int) count( $a['excluir_cats'] ); ?>)</summary>
								<?php foreach ( $cats as $cat ) : ?>
									<label style="display:inline-block;margin:4px 16px 0 0"><input type="checkbox" name="<?php echo esc_attr( $nombre ); ?>[excluir_cats][]" value="<?php echo (int) $cat->term_id; ?>" <?php checked( in_array( (int) $cat->term_id, (array) $a['excluir_cats'], true ) ); ?>> <?php echo esc_html( $cat->name ); ?></label>
								<?php endforeach; ?>
							</details>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="mt-tg-plantilla-tg">Mensaje de Telegram</label></th>
					<td>
						<textarea id="mt-tg-plantilla-tg" class="large-text code" rows="5" name="<?php echo esc_attr( $nombre ); ?>[plantilla_tg]"><?php echo esc_textarea( $a['plantilla_tg'] ); ?></textarea>
						<p class="description">Variables: <code>{titulo}</code> (sale en negrita), <code>{extracto}</code>, <code>{url}</code> (obligatoria), <code>{categoria}</code>, <code>{sitio}</code>. El extracto es la descripción SEO de Rank Math o, si no hay, el extracto de la entrada (máximo 220 caracteres).</p>
						<p><label><input type="checkbox" name="<?php echo esc_attr( $nombre ); ?>[vista_previa]" value="1" <?php checked( 1, (int) $a['vista_previa'] ); ?>> Vista previa grande del enlace (imagen destacada)</label><br>
						<label><input type="checkbox" name="<?php echo esc_attr( $nombre ); ?>[silencioso]" value="1" <?php checked( 1, (int) $a['silencioso'] ); ?>> Publicar sin sonido de notificación</label></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="mt-tg-plantilla-wa">Mensaje de WhatsApp</label></th>
					<td>
						<textarea id="mt-tg-plantilla-wa" class="large-text code" rows="5" name="<?php echo esc_attr( $nombre ); ?>[plantilla_wa]"><?php echo esc_textarea( $a['plantilla_wa'] ); ?></textarea>
						<p class="description">Mismas variables. En WhatsApp, <code>*texto*</code> sale en negrita. WhatsApp no permite publicar en canales de forma automática con su API oficial: este texto aparece en el editor para copiarlo.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="mt-tg-retraso">Espera antes de enviar</label></th>
					<td><input type="number" id="mt-tg-retraso" min="10" max="600" step="5" name="<?php echo esc_attr( $nombre ); ?>[retraso]" value="<?php echo (int) $a['retraso']; ?>" class="small-text"> segundos <p class="description">Da tiempo a WordPress a guardar la imagen destacada, el extracto y la casilla «No publicar» antes del envío.</p></td>
				</tr>
				<tr>
					<th scope="row">Desinstalación</th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( $nombre ); ?>[borrar_datos]" value="1" <?php checked( 1, (int) $a['borrar_datos'] ); ?>> Al eliminar el plugin, borrar todos sus datos</label>
					<p class="description">Se borran los ajustes, el token, el chat privado, el registro y las marcas de «ya publicada» de las entradas. Desactivar o actualizar el plugin no borra nada.</p></td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>

		<h2 class="title">Comprobar</h2>
		<p>Ninguno de estos botones publica nada en el canal.</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:12px">
			<?php wp_nonce_field( 'mt_tg_comprobar' ); ?>
			<input type="hidden" name="action" value="mt_tg_comprobar">
			<button class="button" <?php disabled( 'no' === $estado || 'ilegible' === $estado ); ?>>Comprobar el token</button>
		</form>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
			<?php wp_nonce_field( 'mt_tg_comprobar' ); ?>
			<input type="hidden" name="action" value="mt_tg_comprobar">
			<input type="hidden" name="prueba" value="1">
			<button class="button" <?php disabled( '' === (string) get_option( MT_TG_PRIVADO, '' ) || '' === mt_tg_token() ); ?>>Enviarme un mensaje de prueba por privado</button>
		</form>

		<h2 class="title">Últimos envíos</h2>
		<?php if ( ! is_array( $reg ) || ! $reg ) : ?>
			<p>Todavía no hay envíos.</p>
		<?php else : ?>
			<table class="widefat striped" style="max-width:1100px">
				<thead><tr><th style="width:140px">Fecha</th><th>Entrada</th><th>Resultado</th></tr></thead>
				<tbody>
				<?php foreach ( $reg as $fila ) : ?>
					<tr>
						<td><?php echo esc_html( wp_date( 'd/m/Y H:i', (int) $fila['t'] ) ); ?></td>
						<td><?php echo $fila['id'] ? '<a href="' . esc_url( (string) get_edit_post_link( (int) $fila['id'] ) ) . '">' . esc_html( get_the_title( (int) $fila['id'] ) ) . '</a>' : '—'; ?></td>
						<td><?php echo $fila['ok'] ? '✓ ' : '✗ '; ?><?php echo esc_html( (string) $fila['m'] ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<?php mt_tg_seccion_json(); ?>
	</div>
	<?php
}

/* -------------------------------------------------------------------------
 * Exportar e importar los ajustes (nunca el token ni el chat privado)
 * ---------------------------------------------------------------------- */

add_action(
	'admin_post_mt_tg_exportar',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'No autorizado', 403 );
		}
		check_admin_referer( 'mt_tg_exportar' );
		$datos = array(
			'plugin'    => 'mt-telegram',
			'version'   => MT_TG_VERSION,
			'exportado' => gmdate( 'c' ),
			'sitio'     => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			'ajustes'   => mt_tg_ajustes(),
		);
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="mt-telegram-ajustes-' . gmdate( 'Y-m-d' ) . '.json"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo wp_json_encode( $datos, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON descargado como archivo adjunto.
		exit;
	}
);

/**
 * Aplica un archivo importado ya decodificado. Devuelve '' o el error.
 *
 * @param mixed $json Contenido del archivo.
 */
function mt_tg_importar_datos( $json ) {
	if ( ! is_array( $json ) || ! isset( $json['plugin'], $json['ajustes'] ) || ! is_array( $json['ajustes'] ) ) {
		return 'El archivo no es una exportación válida de MT Telegram.';
	}
	if ( 'mt-telegram' !== $json['plugin'] ) {
		return 'Este archivo es de otro plugin (' . sanitize_key( (string) $json['plugin'] ) . '), no de MT Telegram.';
	}
	$ajustes = $json['ajustes'];
	unset( $ajustes['token'], $ajustes['privado'] ); // Nunca desde un archivo.
	update_option( MT_TG_OPCION, mt_tg_sanear( $ajustes ) );
	return '';
}

add_action(
	'admin_post_mt_tg_importar',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'No autorizado', 403 );
		}
		check_admin_referer( 'mt_tg_importar' );
		$archivo = isset( $_FILES['mt_tg_archivo'] ) && is_array( $_FILES['mt_tg_archivo'] ) ? $_FILES['mt_tg_archivo'] : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Solo se lee el archivo temporal; su contenido se valida abajo.
		$tmp     = isset( $archivo['tmp_name'] ) ? (string) $archivo['tmp_name'] : '';
		if ( '' === $tmp || ! isset( $archivo['error'] ) || UPLOAD_ERR_OK !== (int) $archivo['error'] || ! is_uploaded_file( $tmp ) ) {
			$error = 'No se ha recibido ningún archivo.';
		} elseif ( (int) $archivo['size'] > 1048576 ) {
			$error = 'El archivo es demasiado grande (máximo 1 MB).';
		} else {
			$error = mt_tg_importar_datos( json_decode( (string) file_get_contents( $tmp ), true ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Archivo temporal de la subida.
		}
		set_transient( 'mt_tg_aviso_' . get_current_user_id(), '' === $error ? array( 'success', 'Ajustes importados. El token y el chat privado no se importan: revísalos.' ) : array( 'error', $error ), 120 );
		wp_safe_redirect( admin_url( 'options-general.php?page=mt-telegram' ) . '#mt-tg-json' );
		exit;
	}
);

/** Sección «Exportar e importar ajustes». */
function mt_tg_seccion_json() {
	?>
	<h2 class="title" id="mt-tg-json">Exportar e importar ajustes</h2>
	<p>Guarda una copia de los ajustes en un archivo <code>.json</code> o cárgala en otro sitio. <strong>Por seguridad, el archivo no incluye el token del bot ni tu chat privado:</strong> después de importar, escríbelos a mano.</p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:16px">
		<?php wp_nonce_field( 'mt_tg_exportar' ); ?>
		<input type="hidden" name="action" value="mt_tg_exportar">
		<button type="submit" class="button">Descargar ajustes (.json)</button>
	</form>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" style="display:inline-block" onsubmit="return confirm('Los ajustes actuales se sustituirán por los del archivo. ¿Seguir?');">
		<?php wp_nonce_field( 'mt_tg_importar' ); ?>
		<input type="hidden" name="action" value="mt_tg_importar">
		<label for="mt-tg-archivo" class="screen-reader-text">Archivo de ajustes</label>
		<input id="mt-tg-archivo" type="file" name="mt_tg_archivo" accept=".json,application/json" required>
		<button type="submit" class="button">Importar</button>
	</form>
	<p class="description">Solo se aceptan archivos exportados por MT Telegram (máximo 1 MB). Todo se vuelve a validar al importar, como si lo guardaras a mano.</p>
	<?php
}

/* -------------------------------------------------------------------------
 * Marca de MasterTutoriales
 * ---------------------------------------------------------------------- */
if ( ! function_exists( 'mt_tg_marca' ) ) {
	/**
	 * Cabecera con el logo de MT, el nombre del plugin y los enlaces.
	 *
	 * @param string $plugin Nombre y versión del plugin.
	 */
	function mt_tg_marca( $plugin ) {
		$logo = get_site_icon_url( 80 );
		?>
		<div class="mt-marca">
			<?php if ( $logo ) : ?>
				<img class="mt-marca__logo" src="<?php echo esc_url( $logo ); ?>" width="40" height="40" alt="">
			<?php endif; ?>
			<div class="mt-marca__texto">
				<strong>MasterTutoriales</strong>
				<span><?php echo esc_html( $plugin ); ?></span>
			</div>
			<nav class="mt-marca__enlaces" aria-label="Enlaces de MasterTutoriales">
				<a href="https://mastertutoriales.com/" target="_blank" rel="noopener">mastertutoriales.com</a>
				<a href="https://github.com/MasterTutoriales/mt-plugins" target="_blank" rel="noopener">GitHub</a>
			</nav>
		</div>
		<style>
			.mt-marca{display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin:16px 0 8px;padding:12px 16px;background:#fff;border:1px solid #dcdcde;border-left:4px solid #EC0008;border-radius:4px;max-width:1100px;box-sizing:border-box}
			.mt-marca__logo{border-radius:8px;flex:0 0 auto}
			.mt-marca__texto{display:flex;flex-direction:column;line-height:1.3}
			.mt-marca__texto strong{font-size:15px}
			.mt-marca__texto span{color:#50575e}
			.mt-marca__enlaces{margin-left:auto;display:flex;gap:16px}
			.mt-marca__enlaces a{text-decoration:none;font-weight:600}
		</style>
		<?php
	}
}

add_filter(
	'plugin_row_meta',
	function ( $enlaces, $archivo ) {
		if ( plugin_basename( __FILE__ ) === $archivo ) {
			$enlaces[] = '<a href="https://mastertutoriales.com/" target="_blank" rel="noopener">MasterTutoriales</a>';
			$enlaces[] = '<a href="https://github.com/MasterTutoriales/mt-plugins" target="_blank" rel="noopener">GitHub</a>';
		}
		return $enlaces;
	},
	10,
	2
);

add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	function ( $enlaces ) {
		array_unshift( $enlaces, '<a href="' . esc_url( admin_url( 'options-general.php?page=mt-telegram' ) ) . '">Ajustes</a>' );
		return $enlaces;
	}
);
