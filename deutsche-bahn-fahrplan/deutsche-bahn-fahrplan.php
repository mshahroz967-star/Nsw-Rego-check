<?php
/**
 * Plugin Name: Deutsche Bahn Fahrplan
 * Description: Embed Deutsche Bahn station boards and direct connections in WordPress posts and pages.
 * Version: 1.1.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * Text Domain: deutsche-bahn-fahrplan
 *
 * @package Deutsche_Bahn_Fahrplan
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DBF_PLUGIN_FILE', __FILE__ );
define( 'DBF_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'DBF_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'DBF_PLUGIN_VERSION', '1.1.0' );

require_once DBF_PLUGIN_DIR . 'includes/class-dbf-timetable.php';
require_once DBF_PLUGIN_DIR . 'includes/class-dbf-stada.php';
require_once DBF_PLUGIN_DIR . 'includes/class-dbf-openboards.php';
require_once DBF_PLUGIN_DIR . 'includes/class-dbf-demo.php';
require_once DBF_PLUGIN_DIR . 'includes/class-dbf-client.php';
require_once DBF_PLUGIN_DIR . 'includes/class-dbf-service.php';
require_once DBF_PLUGIN_DIR . 'includes/class-dbf-ajax.php';
require_once DBF_PLUGIN_DIR . 'includes/class-dbf-admin.php';

/**
 * Main plugin bootstrap.
 */
class DBF_Plugin {

	const OPTION_KEY = 'dbf_fahrplan_options';

	/**
	 * Boot hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
		add_shortcode( 'db_fahrplan', array( __CLASS__, 'shortcode_fahrplan' ) );
		add_shortcode( 'db_abfahrten', array( __CLASS__, 'shortcode_departures' ) );
		DBF_Ajax::register();

		if ( is_admin() ) {
			DBF_Admin::register();
		}
	}

	/**
	 * Default options.
	 *
	 * @return array<string,mixed>
	 */
	public static function default_options() {
		return array(
			'client_id'     => '',
			'api_key'       => '',
			'force_demo'    => 0,
			'default_from'  => 'Berlin Hbf',
			'default_to'    => 'Hamburg Hbf',
			'default_limit' => 8,
		);
	}

	/**
	 * Merged plugin options.
	 *
	 * @return array<string,mixed>
	 */
	public static function options() {
		$stored = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		return array_merge( self::default_options(), $stored );
	}

	/**
	 * Register front-end assets.
	 *
	 * @return void
	 */
	public static function register_assets() {
		wp_register_style(
			'dbf-fahrplan',
			DBF_PLUGIN_URL . 'assets/css/fahrplan.css',
			array(),
			DBF_PLUGIN_VERSION
		);

		wp_register_script(
			'dbf-fahrplan',
			DBF_PLUGIN_URL . 'assets/js/fahrplan.js',
			array(),
			DBF_PLUGIN_VERSION,
			true
		);
	}

	/**
	 * Full Fahrplan widget shortcode.
	 *
	 * @param array<string,string>|string $atts Shortcode attributes.
	 * @return string
	 */
	public static function shortcode_fahrplan( $atts ) {
		$options = self::options();
		$atts    = shortcode_atts(
			array(
				'mode'    => 'connections',
				'from'    => $options['default_from'],
				'to'      => $options['default_to'],
				'station' => $options['default_from'],
				'limit'   => (string) $options['default_limit'],
			),
			$atts,
			'db_fahrplan'
		);

		return self::render_widget( $atts, false );
	}

	/**
	 * Compact departure board shortcode.
	 *
	 * @param array<string,string>|string $atts Shortcode attributes.
	 * @return string
	 */
	public static function shortcode_departures( $atts ) {
		$options = self::options();
		$atts    = shortcode_atts(
			array(
				'station' => $options['default_from'],
				'limit'   => (string) $options['default_limit'],
			),
			$atts,
			'db_abfahrten'
		);

		$atts['mode'] = 'departures';
		$atts['from'] = $atts['station'];
		$atts['to']   = $options['default_to'];

		return self::render_widget( $atts, true );
	}

	/**
	 * Render the widget markup.
	 *
	 * @param array<string,string> $atts    Attributes.
	 * @param bool                 $compact Compact board-only layout.
	 * @return string
	 */
	private static function render_widget( array $atts, $compact ) {
		self::enqueue_widget_assets();

		$mode = in_array( $atts['mode'], array( 'connections', 'departures', 'arrivals' ), true ) ? $atts['mode'] : 'connections';
		$id   = function_exists( 'wp_unique_id' ) ? 'dbf-' . wp_unique_id() : 'dbf-' . uniqid();
		$now  = new DateTimeImmutable( 'now', DBF_Timetable::timezone() );

		ob_start();
		?>
		<div
			class="dbf-widget<?php echo $compact ? ' dbf-widget--compact' : ''; ?>"
			id="<?php echo esc_attr( $id ); ?>"
			data-mode="<?php echo esc_attr( $mode ); ?>"
			data-limit="<?php echo esc_attr( (string) max( 1, min( 20, (int) $atts['limit'] ) ) ); ?>"
			data-compact="<?php echo $compact ? '1' : '0'; ?>"
			data-ajax-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
			data-nonce="<?php echo esc_attr( wp_create_nonce( 'dbf_fahrplan' ) ); ?>"
		>
			<div class="dbf-widget__header">
				<div>
					<p class="dbf-widget__kicker">Fahrplan</p>
					<h2 class="dbf-widget__title"><?php
					if ( $compact || 'departures' === $mode ) {
						echo 'Abfahrten';
					} elseif ( 'arrivals' === $mode ) {
						echo 'Ankünfte';
					} else {
						echo 'Zugverbindungen';
					}
					?></h2>
				</div>
				<p class="dbf-widget__clock"><?php echo esc_html( $now->format( 'd.m.Y H:i' ) ); ?> Uhr</p>
			</div>

			<?php if ( ! $compact ) : ?>
				<div class="dbf-tabs" role="tablist" aria-label="Fahrplanmodus">
					<button type="button" class="dbf-tab<?php echo 'connections' === $mode ? ' is-active' : ''; ?>" data-mode="connections" role="tab">Verbindung</button>
					<button type="button" class="dbf-tab<?php echo 'departures' === $mode ? ' is-active' : ''; ?>" data-mode="departures" role="tab">Abfahrt</button>
					<button type="button" class="dbf-tab<?php echo 'arrivals' === $mode ? ' is-active' : ''; ?>" data-mode="arrivals" role="tab">Ankunft</button>
				</div>
			<?php endif; ?>

			<form class="dbf-form" novalidate>
				<div class="dbf-form__connections<?php echo 'connections' === $mode ? '' : ' is-hidden'; ?>">
					<label class="dbf-field">
						<span>Von</span>
						<input type="text" name="from" value="<?php echo esc_attr( $atts['from'] ); ?>" autocomplete="off" data-station-input />
						<ul class="dbf-suggest" hidden></ul>
					</label>
					<button type="button" class="dbf-swap" aria-label="Start und Ziel tauschen">⇄</button>
					<label class="dbf-field">
						<span>Nach</span>
						<input type="text" name="to" value="<?php echo esc_attr( $atts['to'] ); ?>" autocomplete="off" data-station-input />
						<ul class="dbf-suggest" hidden></ul>
					</label>
				</div>

				<div class="dbf-form__board<?php echo 'connections' === $mode ? ' is-hidden' : ''; ?>">
					<label class="dbf-field dbf-field--wide">
						<span>Bahnhof</span>
						<input type="text" name="station" value="<?php echo esc_attr( $atts['station'] ); ?>" autocomplete="off" data-station-input />
						<ul class="dbf-suggest" hidden></ul>
					</label>
				</div>

				<label class="dbf-field">
					<span>Datum / Uhrzeit</span>
					<input type="datetime-local" name="datetime" value="<?php echo esc_attr( $now->format( 'Y-m-d\TH:i' ) ); ?>" />
				</label>

				<button type="submit" class="dbf-submit">Suchen</button>
			</form>

			<div class="dbf-status" role="status" aria-live="polite"></div>
			<div class="dbf-results" hidden></div>
			<p class="dbf-attribution">
				Fahrplandaten: Deutsche Bahn AG.
				Verbindungen mit Umstieg und Tickets auf
				<a href="https://www.bahn.de/" target="_blank" rel="noopener noreferrer">bahn.de</a>.
			</p>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Enqueue widget assets and localize AJAX settings.
	 *
	 * @return void
	 */
	private static function enqueue_widget_assets() {
		wp_enqueue_style( 'dbf-fahrplan' );
		wp_enqueue_script( 'dbf-fahrplan' );
	}
}

register_activation_hook(
	__FILE__,
	static function () {
		if ( false === get_option( DBF_Plugin::OPTION_KEY ) ) {
			add_option( DBF_Plugin::OPTION_KEY, DBF_Plugin::default_options() );
		}
	}
);

DBF_Plugin::init();
