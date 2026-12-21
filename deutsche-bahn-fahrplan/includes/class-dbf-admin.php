<?php
/**
 * Settings screen for API credentials.
 *
 * @package Deutsche_Bahn_Fahrplan
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin settings.
 */
class DBF_Admin {

	/**
	 * Register admin hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'settings' ) );
	}

	/**
	 * Add the options page.
	 *
	 * @return void
	 */
	public static function menu() {
		add_options_page(
			'DB Fahrplan',
			'DB Fahrplan',
			'manage_options',
			'deutsche-bahn-fahrplan',
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Register settings.
	 *
	 * @return void
	 */
	public static function settings() {
		register_setting(
			'dbf_fahrplan',
			DBF_Plugin::OPTION_KEY,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => DBF_Plugin::default_options(),
			)
		);
	}

	/**
	 * Sanitize settings.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string,mixed>
	 */
	public static function sanitize( $input ) {
		$input   = is_array( $input ) ? $input : array();
		$current = DBF_Plugin::options();

		$api_key = isset( $input['api_key'] ) ? trim( (string) $input['api_key'] ) : '';
		if ( '' === $api_key ) {
			$api_key = isset( $current['api_key'] ) ? (string) $current['api_key'] : '';
		}

		return array(
			'client_id'      => isset( $input['client_id'] ) ? sanitize_text_field( $input['client_id'] ) : '',
			'api_key'        => sanitize_text_field( $api_key ),
			'force_demo'     => empty( $input['force_demo'] ) ? 0 : 1,
			'default_from'   => isset( $input['default_from'] ) ? sanitize_text_field( $input['default_from'] ) : 'Berlin Hbf',
			'default_to'     => isset( $input['default_to'] ) ? sanitize_text_field( $input['default_to'] ) : 'Hamburg Hbf',
			'default_limit'  => isset( $input['default_limit'] ) ? max( 1, min( 20, (int) $input['default_limit'] ) ) : 8,
		);
	}

	/**
	 * Render the settings page.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$options = DBF_Plugin::options();
		?>
		<div class="wrap">
			<h1>Deutsche Bahn Fahrplan</h1>
			<p>
				Dieses Plugin zeigt Bahnhofstafeln und Direktverbindungen aus den
				offiziellen APIs <strong>OpenBoards</strong> und <strong>StaDa</strong>.
				bahn.de selbst darf nicht automatisiert ausgelesen werden.
			</p>
			<p>
				Lege ein kostenloses Konto im
				<a href="https://developers.deutschebahn.com/db-api-marketplace/" target="_blank" rel="noopener noreferrer">DB API Marketplace</a>
				an und erstelle eine App. Abonniere mit derselben App die Produkte
				<em>OpenBoards</em> und <em>StaDa - Station Data</em>.
				Trage danach Client-ID und API-Key hier ein. Eine zweite App ist nicht nötig.
			</p>
			<p>Shortcode für Beiträge und Seiten: <code>[db_fahrplan]</code></p>
			<form method="post" action="options.php">
				<?php settings_fields( 'dbf_fahrplan' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="dbf-client-id">DB Client-ID</label></th>
						<td>
							<input class="regular-text" id="dbf-client-id" name="<?php echo esc_attr( DBF_Plugin::OPTION_KEY ); ?>[client_id]" type="text" value="<?php echo esc_attr( $options['client_id'] ); ?>" autocomplete="off" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="dbf-api-key">DB API-Key</label></th>
						<td>
							<input class="regular-text" id="dbf-api-key" name="<?php echo esc_attr( DBF_Plugin::OPTION_KEY ); ?>[api_key]" type="password" value="" placeholder="<?php echo $options['api_key'] ? 'Gespeichert – leer lassen zum Behalten' : ''; ?>" autocomplete="new-password" />
						</td>
					</tr>
					<tr>
						<th scope="row">Demo-Modus</th>
						<td>
							<label>
								<input name="<?php echo esc_attr( DBF_Plugin::OPTION_KEY ); ?>[force_demo]" type="checkbox" value="1" <?php checked( ! empty( $options['force_demo'] ) ); ?> />
								Auch mit API-Schlüssel Demo-Daten anzeigen
							</label>
							<p class="description">Ohne API-Schlüssel läuft das Widget automatisch mit Demo-Daten.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="dbf-default-from">Standard Start</label></th>
						<td><input class="regular-text" id="dbf-default-from" name="<?php echo esc_attr( DBF_Plugin::OPTION_KEY ); ?>[default_from]" type="text" value="<?php echo esc_attr( $options['default_from'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="dbf-default-to">Standard Ziel</label></th>
						<td><input class="regular-text" id="dbf-default-to" name="<?php echo esc_attr( DBF_Plugin::OPTION_KEY ); ?>[default_to]" type="text" value="<?php echo esc_attr( $options['default_to'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="dbf-default-limit">Anzahl Ergebnisse</label></th>
						<td><input id="dbf-default-limit" name="<?php echo esc_attr( DBF_Plugin::OPTION_KEY ); ?>[default_limit]" type="number" min="1" max="20" value="<?php echo esc_attr( (string) $options['default_limit'] ); ?>" /></td>
					</tr>
				</table>
				<?php submit_button( 'Einstellungen speichern' ); ?>
			</form>
			<h2>Weitere Shortcodes</h2>
			<ul>
				<li><code>[db_fahrplan]</code> – Verbindungssuche, Abfahrten und Ankünfte</li>
				<li><code>[db_fahrplan mode="departures" station="Berlin Hbf"]</code> – feste Abfahrtstafel</li>
				<li><code>[db_abfahrten station="München Hbf" limit="10"]</code> – kompakte Abfahrtstafel</li>
			</ul>
			<p>
				Datenquelle: Deutsche Bahn AG, OpenBoards und StaDa.
				StaDa steht unter
				<a href="https://creativecommons.org/licenses/by/4.0/" target="_blank" rel="noopener noreferrer">CC BY 4.0</a>.
				Das Plugin lädt die StaDa-Bahnhofsliste höchstens einmal täglich und sucht danach lokal.
			</p>
		</div>
		<?php
	}
}
