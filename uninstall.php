<?php
// SPDX-FileCopyrightText: 2026 Angel I. Matos Rivas <https://mastertutoriales.com>
// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * Desinstalación de MT Telegram.
 *
 * Los envíos programados se cancelan siempre. Los datos solo se borran si en
 * Ajustes › MT Telegram › Desinstalación está marcada la casilla.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

wp_unschedule_hook( 'mt_telegram_enviar' );

$mt_tg_ajustes = get_option( 'mt_telegram_ajustes', array() );
if ( ! is_array( $mt_tg_ajustes ) || empty( $mt_tg_ajustes['borrar_datos'] ) ) {
	return;
}

delete_option( 'mt_telegram_ajustes' );
delete_option( 'mt_telegram_token' );
delete_option( 'mt_telegram_privado' );
delete_option( 'mt_telegram_registro' );
delete_post_meta_by_key( '_mt_telegram_enviado' );
delete_post_meta_by_key( '_mt_telegram_no' );
