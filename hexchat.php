<?php
/**
 * Plugin Name:       HexChat
 * Plugin URI:        https://github.com/hexf1ow/hexchat
 * Description:       AI chat widget for WordPress. Free, open source, bring your own API key. Answers from your own site content and hands over to a human when it is unsure.
 * Version:           0.6.4
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Hex Flow
 * Author URI:        https://www.hexflow.com.au/
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       hexchat
 *
 * @package HexChat
 */

defined( 'ABSPATH' ) || exit;

define( 'HEXCHAT_VERSION', '0.6.4' );
define( 'HEXCHAT_FILE', __FILE__ );
define( 'HEXCHAT_DIR', plugin_dir_path( __FILE__ ) );
define( 'HEXCHAT_URL', plugin_dir_url( __FILE__ ) );

require_once HEXCHAT_DIR . 'includes/class-hexchat-crypto.php';
require_once HEXCHAT_DIR . 'includes/class-hexchat-store.php';
require_once HEXCHAT_DIR . 'includes/class-hexchat-conversations.php';
require_once HEXCHAT_DIR . 'includes/class-hexchat-delegation.php';
require_once HEXCHAT_DIR . 'includes/class-hexchat-retrieval.php';
require_once HEXCHAT_DIR . 'includes/providers/class-hexchat-provider.php';
require_once HEXCHAT_DIR . 'includes/providers/class-hexchat-provider-openai.php';
require_once HEXCHAT_DIR . 'includes/providers/class-hexchat-provider-anthropic.php';
require_once HEXCHAT_DIR . 'includes/providers/class-hexchat-provider-gemini.php';
require_once HEXCHAT_DIR . 'includes/providers/class-hexchat-provider-wp.php';
require_once HEXCHAT_DIR . 'includes/class-hexchat-settings.php';
require_once HEXCHAT_DIR . 'includes/class-hexchat-admin.php';
require_once HEXCHAT_DIR . 'includes/class-hexchat-rest.php';

/**
 * Default option set. Kept in one place so activation, settings and REST agree.
 *
 * @return array
 */
function hexchat_defaults() {
	return array(
		'enabled'        => 1,
		'provider'       => 'openai',
		'base_url'       => 'https://api.openai.com/v1',
		'model'          => 'gpt-4o-mini',
		'temperature'    => 0.3,
		'max_tokens'     => 500,
		'max_message'    => 1500,
		'rate_limit'     => 20,
		'greeting'       => 'Hi! Ask me what we do, how it works, or what it costs — I answer from this site.',
		'system_prompt'  => 'You are a helpful assistant for this website. Answer only from the CONTEXT provided. If the answer is not in the context, say you are not sure and offer to pass the question to a person. Never invent prices, phone numbers, addresses or legal claims. Keep answers under 90 words, plain English, no marketing padding.',
		'handover_email' => '',
		'strict_wall'    => 0,
		'greeting_reply' => 'Hi! Ask me anything about what we do, how it works or what it costs — I answer from this website. If I cannot find it here, I will pass you to the team.',
		'no_answer_text' => 'I can only answer from what is written on this website, and I could not find anything here about that. I have not passed this to anyone yet — if you leave the question with our team they can help.',
		'index_types'    => array( 'page', 'post' ),
		'daily_cap'      => 200,
		'retention_days' => 30,
		'brand_colour'   => '',
		'logo_url'       => '',
		'avatar_id'      => 0,
		'subtitle'       => 'AI assistant · answers from this site',
		'position'       => 'right',
		'title'          => 'Chat with us',
	);
}

/**
 * Get one option with the default fallback.
 *
 * @param string $key Option key.
 * @return mixed
 */
function hexchat_opt( $key ) {
	$defaults = hexchat_defaults();
	$value    = get_option( 'hexchat_' . $key, isset( $defaults[ $key ] ) ? $defaults[ $key ] : '' );
	if ( '' === $value && isset( $defaults[ $key ] ) ) {
		return $defaults[ $key ];
	}
	return $value;
}

/**
 * Read a numeric option with a floor, falling back to the shipped default.
 *
 * WordPress writes an empty string for any registered option that is missing
 * from the submitted form, so a value can legitimately arrive as 0. Treating
 * that as "use the default" keeps a mis-saved screen from breaking the chat.
 *
 * @param string $key Option key without the hexchat_ prefix.
 * @param int    $min Lowest acceptable value.
 * @return int
 */
function hexchat_num( $key, $min = 1 ) {
	$value    = (int) hexchat_opt( $key );
	$defaults = hexchat_defaults();

	if ( $value < $min ) {
		$value = isset( $defaults[ $key ] ) ? (int) $defaults[ $key ] : $min;
	}

	return ( $value < $min ) ? $min : $value;
}

/**
 * Which provider to use.
 *
 * An unsaved choice is not the same as a deliberate one: on WordPress 7.0+ the
 * core AI Client is there, so a fresh install answers with no key and no
 * third-party account. A saved choice always wins.
 *
 * @return string
 */
function hexchat_provider_slug() {
	$saved = sanitize_key( (string) get_option( 'hexchat_provider', '' ) );

	if ( in_array( $saved, array( 'openai', 'anthropic', 'gemini', 'wordpress' ), true ) ) {
		return $saved;
	}

	return hexchat_core_ai_available() ? 'wordpress' : 'openai';
}

/**
 * Whether WordPress's own AI Client can actually answer on this site.
 *
 * The function existing is not enough: a stock WordPress 7.0+ ships the client
 * with no provider registered, and calling it then fails with
 * "No models found". So the registry is asked, and only a configured provider
 * counts.
 *
 * @return bool
 */
function hexchat_core_ai_available() {
	if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
		return false;
	}

	if ( function_exists( 'wp_supports_ai' ) && ! wp_supports_ai() ) {
		return false;
	}

	if ( ! class_exists( '\WordPress\AiClient\AiClient' ) ) {
		return false;
	}

	try {
		$registry = \WordPress\AiClient\AiClient::defaultRegistry();
		$ids      = (array) $registry->getRegisteredProviderIds();

		foreach ( $ids as $id ) {
			if ( $registry->isProviderConfigured( $id ) ) {
				return true;
			}
		}
	} catch ( \Throwable $e ) {
		return false;
	}

	return false;
}

/**
 * Build the configured provider.
 *
 * @return HexChat_Provider|WP_Error
 */
function hexchat_provider() {
	$key      = HexChat_Crypto::get_api_key();
	$base_url = (string) hexchat_opt( 'base_url' );
	$model    = (string) hexchat_opt( 'model' );

	if ( '' === $key && 'wordpress' !== hexchat_provider_slug() ) {
		return new WP_Error( 'hexchat_no_key', __( 'No API key saved yet.', 'hexchat' ) );
	}

	switch ( hexchat_provider_slug() ) {
		case 'wordpress':
			return new HexChat_Provider_WP( $key, $model, $base_url );
		case 'anthropic':
			return new HexChat_Provider_Anthropic( $key, $model, $base_url );
		case 'gemini':
			return new HexChat_Provider_Gemini( $key, $model, $base_url );
		default:
			return new HexChat_Provider_OpenAI( $key, $model, $base_url );
	}
}

/**
 * Activation: transcript table + defaults.
 */
function hexchat_activate() {
	HexChat_Store::install();
	HexChat_Conversations::install();

	foreach ( hexchat_defaults() as $key => $value ) {
		/*
		 * Do not pre-set a provider. Writing 'openai' here would lock a fresh
		 * install to a paid key even on WordPress 7.0+, where the core AI Client
		 * can answer with no account at all. An empty value means "choose the
		 * best that is available", which hexchat_provider_slug() resolves.
		 */
		if ( 'provider' === $key ) {
			continue;
		}

		if ( false === get_option( 'hexchat_' . $key, false ) ) {
			add_option( 'hexchat_' . $key, $value );
		}
	}
	if ( ! wp_next_scheduled( 'hexchat_prune' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'hexchat_prune' );
	}
}
register_activation_hook( __FILE__, 'hexchat_activate' );

/**
 * Deactivation: clear the scheduled clean-up.
 *
 * @return void
 */
function hexchat_deactivate() {
	$timestamp = wp_next_scheduled( 'hexchat_prune' );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, 'hexchat_prune' );
	}
}
register_deactivation_hook( __FILE__, 'hexchat_deactivate' );


/**
 * Boot the plugin.
 */
function hexchat_boot() {

	HexChat_Settings::init();
	HexChat_Rest::init();
	HexChat_Admin::init();
	HexChat_Delegation::init();

	// An update never runs the activation hook, so create the conversation
	// tables here when the stored schema version is behind.
	HexChat_Conversations::maybe_install();

	add_action( 'hexchat_prune', 'hexchat_run_prune' );

	// Self-heal the clean-up schedule: sites that updated instead of reactivating
	// never ran the activation hook, so the event can be missing.
	if ( ! wp_next_scheduled( 'hexchat_prune' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'hexchat_prune' );
	}

	// Show the widget unless the owner has explicitly switched it off (value '0')
	// and a key is saved. An empty/missing value means "on", because WordPress
	// writes an empty string for any registered option absent from a saved form.
	$hexchat_flag = get_option( 'hexchat_enabled', '1' );
	$hexchat_ready = HexChat_Crypto::has_api_key() || 'wordpress' === hexchat_provider_slug();
	if ( '0' !== (string) $hexchat_flag && $hexchat_ready ) {
		add_action( 'wp_enqueue_scripts', 'hexchat_enqueue_widget' );
		add_action( 'wp_footer', 'hexchat_render_mount' );
	}
}
add_action( 'plugins_loaded', 'hexchat_boot' );

/**
 * Front-end assets.
 */
/**
 * Accept "#ff6a00", "ff6a00", "#f60" or "f60" and return a sanitised hex colour.
 *
 * @param string $value Raw setting value.
 * @return string Empty string when the value is not a colour.
 */
function hexchat_normalise_colour( $value ) {
	$value = trim( (string) $value );

	if ( '' === $value ) {
		return '';
	}

	if ( '#' !== substr( $value, 0, 1 ) ) {
		$value = '#' . $value;
	}

	$hex = sanitize_hex_color( $value );

	return $hex ? $hex : '';
}

/**
 * Daily clean-up of old transcripts, honouring the retention setting.
 *
 * @return void
 */
function hexchat_run_prune() {
	HexChat_Store::prune();
	HexChat_Conversations::prune();
}

function hexchat_enqueue_widget() {
	wp_enqueue_style( 'hexchat-widget', HEXCHAT_URL . 'assets/css/widget.css', array(), HEXCHAT_VERSION );
	wp_enqueue_script( 'hexchat-widget', HEXCHAT_URL . 'assets/js/widget.js', array(), HEXCHAT_VERSION, true );

	$brand = hexchat_normalise_colour( (string) hexchat_opt( 'brand_colour' ) );

	$logo = trim( (string) hexchat_opt( 'logo_url' ) );
	if ( '' === $logo ) {
		$logo = HEXCHAT_URL . 'assets/img/logo.png';
	}

	// An uploaded photo, if there is one, is what the visitor sees. It replaces
	// the fixed mark in both the launcher and the chat header. Anything that is
	// not a real image attachment is ignored, so a deleted file never leaves a
	// broken picture on the site.
	$avatar     = '';
	$avatar_id  = (int) hexchat_opt( 'avatar_id' );

	if ( $avatar_id > 0 && wp_attachment_is_image( $avatar_id ) ) {
		$avatar = (string) wp_get_attachment_image_url( $avatar_id, 'thumbnail' );

		if ( '' === $avatar ) {
			$avatar = (string) wp_get_attachment_image_url( $avatar_id, 'medium' );
		}
	}

	wp_localize_script(
		'hexchat-widget',
		'HexChatConfig',
		array(
			'endpoint'  => esc_url_raw( rest_url( 'hexchat/v1/chat' ) ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'cssUrl'    => HEXCHAT_URL . 'assets/css/widget.css?ver=' . HEXCHAT_VERSION,
			'title'     => (string) hexchat_opt( 'title' ),
			'greeting'  => (string) hexchat_opt( 'greeting' ),
			'position'  => (string) hexchat_opt( 'position' ),
			'brand'     => $brand,
			'logo'      => esc_url_raw( $logo ),
			'avatar'    => esc_url_raw( $avatar ),
			'subtitle'  => (string) hexchat_opt( 'subtitle' ),
			'handover'  => (string) hexchat_opt( 'handover_email' ),
			'maxLength' => (int) hexchat_opt( 'max_message' ),
		)
	);
}

/**
 * Print the widget mount point.
 */
function hexchat_render_mount() {
	echo '<div id="hexchat-root" aria-live="polite"></div>';
}
