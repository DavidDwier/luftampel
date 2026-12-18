<?php
/*
 * Plugin Name:       Live Widget Luftdaten.info
 * Plugin URI:        https://github.com/ftpproxy/luftdaten-wordpress-plugin
 * Description:       Plugin with widget to show live data from a sensor.community sensor
 * Version:           1.5.0
 * Requires at least: 5.3
 * Requires PHP:      7.4
 * Author:            Andreas Schoenberg, Bleeptrack, sharkavid
 * Author URI:        https://github.com/ftpproxy/
 * License:           GPL2
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       live-widget-luftdaten
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'LDA_TEXTDOMAIN', 'live-widget-luftdaten' );

/**
 * Keys in a widget instance that are settings and not sensors.
 */
function lda_setting_keys() {
	return array( 'title', 'neuersensor', 'unit', 'addtext', 'addtextcheck', 'timestamp' );
}

/**
 * Parse a comma separated list of sensor IDs into a clean list of integers.
 *
 * @param string $list Comma separated IDs.
 * @return int[]
 */
function lda_parse_sensor_ids( $list ) {
	$ids = array();
	foreach ( explode( ',', (string) $list ) as $value ) {
		// Remove whitespace and "wrong" quotes copied from the WordPress editor.
		$value = trim( $value, " \t\n\r\0\x0B\"'“”″" );
		if ( '' !== $value && ctype_digit( $value ) ) {
			$ids[] = (int) $value;
		}
	}
	return array_values( array_unique( $ids ) );
}

/**
 * Return all Sensor objects from a widget instance.
 * Also repairs sensors saved by older versions (wrong ID because of the old PHP 4 constructor).
 *
 * @param array $instance Widget instance.
 * @return Sensor[]
 */
function lda_get_sensors( $instance ) {
	$sensors = array();
	if ( ! is_array( $instance ) ) {
		return $sensors;
	}
	foreach ( $instance as $key => $value ) {
		if ( in_array( (string) $key, lda_setting_keys(), true ) ) {
			continue;
		}
		if ( $value instanceof Sensor ) {
			if ( is_numeric( $key ) && (int) $key > 0 && (int) $value->id !== (int) $key ) {
				$value->id = (int) $key;
			}
			$sensors[ $key ] = $value;
		}
	}
	return $sensors;
}

/**
 * Average all sensor values of the last measurements.
 *
 * @param Sensor $sensor Sensor.
 * @return array value_type => average, plus 'timestamp' (UTC string) if available.
 */
function lda_average_values( $sensor ) {
	$sums    = array();
	$counts  = array();
	$result  = array();
	$results = $sensor->fetchJson();

	if ( ! is_array( $results ) ) {
		return $result;
	}

	foreach ( $results as $item ) {
		if ( ! isset( $item->sensordatavalues ) || ! is_array( $item->sensordatavalues ) ) {
			continue;
		}
		foreach ( $item->sensordatavalues as $values ) {
			if ( ! isset( $values->value_type, $values->value ) || ! is_numeric( $values->value ) ) {
				continue;
			}
			$type            = (string) $values->value_type;
			$sums[ $type ]   = ( $sums[ $type ] ?? 0 ) + (float) $values->value;
			$counts[ $type ] = ( $counts[ $type ] ?? 0 ) + 1;
		}
		if ( isset( $item->timestamp ) ) {
			$result['timestamp'] = (string) $item->timestamp;
		}
	}

	foreach ( $sums as $type => $sum ) {
		$result[ $type ] = $sum / $counts[ $type ];
	}

	return $result;
}

/**
 * Shared update logic for both widgets.
 *
 * @param array $new_instance New values.
 * @param array $old_instance Old values.
 * @return array
 */
function lda_update_instance( $new_instance, $old_instance ) {
	$old_instance = is_array( $old_instance ) ? $old_instance : array();
	$instance     = $old_instance;

	$new_ids = sanitize_text_field( $new_instance['neuersensor'] ?? '' );
	$old_ids = $old_instance['neuersensor'] ?? '';

	if ( $new_ids !== $old_ids ) {
		// Sensor list changed: rebuild all sensors.
		$instance = array();
		foreach ( lda_parse_sensor_ids( $new_ids ) as $id ) {
			$instance[ $id ] = new Sensor( $id );
		}
	} else {
		// Same sensors: update custom labels ("<sensorid>_<value_type>").
		$sensors = lda_get_sensors( $instance );
		foreach ( $new_instance as $key => $value ) {
			$parts = explode( '_', (string) $key, 2 );
			if ( 2 === count( $parts ) && isset( $sensors[ $parts[0] ] ) ) {
				$sensors[ $parts[0] ]->updateItem( trim( $parts[1] ), sanitize_text_field( $value ) );
			}
		}
	}

	$instance['title']       = sanitize_text_field( $new_instance['title'] ?? '' );
	$instance['neuersensor'] = $new_ids;

	return $instance;
}


class LuftdatenAmpel extends WP_Widget {

	public function __construct() {
		parent::__construct(
			false,
			__( 'Luftdaten Ampel', LDA_TEXTDOMAIN ),
			array( 'description' => __( 'Colorful traffic light for PM10 and PM2.5 values.', LDA_TEXTDOMAIN ) )
		);
	}

	public function form( $instance ) {
		// Do not use wp_parse_args(): array_merge() would renumber the sensor keys.
		$instance = (array) $instance + array(
				'title'        => '',
				'neuersensor'  => '',
				'unit'         => '',
				'addtextcheck' => '',
				'addtext'      => '',
				'timestamp'    => '',
		);
		?>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>"><?php esc_html_e( 'Widget Titel', LDA_TEXTDOMAIN ); ?></label>
			<input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'title' ) ); ?>" type="text" value="<?php echo esc_attr( $instance['title'] ); ?>" />
		</p>

		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'neuersensor' ) ); ?>"><?php esc_html_e( 'Sensor IDs Kommagetrennt', LDA_TEXTDOMAIN ); ?></label>
			<input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'neuersensor' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'neuersensor' ) ); ?>" type="text" value="<?php echo esc_attr( $instance['neuersensor'] ); ?>" />
		</p>

		<p>
			<input class="checkbox" type="checkbox" <?php checked( $instance['unit'], 'on' ); ?> id="<?php echo esc_attr( $this->get_field_id( 'unit' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'unit' ) ); ?>" />
			<label for="<?php echo esc_attr( $this->get_field_id( 'unit' ) ); ?>"><?php esc_html_e( 'Show Unit?', LDA_TEXTDOMAIN ); ?></label>
		</p>

		<p>
			<input class="checkbox" type="checkbox" <?php checked( $instance['addtextcheck'], 'on' ); ?> id="<?php echo esc_attr( $this->get_field_id( 'addtextcheck' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'addtextcheck' ) ); ?>" />
			<label for="<?php echo esc_attr( $this->get_field_id( 'addtextcheck' ) ); ?>"><?php esc_html_e( 'Show additional Text?', LDA_TEXTDOMAIN ); ?></label>
		</p>

		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'addtext' ) ); ?>"><?php esc_html_e( 'additional Text', LDA_TEXTDOMAIN ); ?></label>
			<input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'addtext' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'addtext' ) ); ?>" type="text" value="<?php echo esc_attr( $instance['addtext'] ); ?>" />
		</p>

		<p>
			<input class="checkbox" type="checkbox" <?php checked( $instance['timestamp'], 'on' ); ?> id="<?php echo esc_attr( $this->get_field_id( 'timestamp' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'timestamp' ) ); ?>" />
			<label for="<?php echo esc_attr( $this->get_field_id( 'timestamp' ) ); ?>"><?php esc_html_e( 'Show Timestamp?', LDA_TEXTDOMAIN ); ?></label>
		</p>
		<?php
		return '';
	}

	public function update( $new_instance, $old_instance ) {
		$instance = lda_update_instance( $new_instance, $old_instance );

		$instance['unit']         = empty( $new_instance['unit'] ) ? '' : 'on';
		$instance['addtextcheck'] = empty( $new_instance['addtextcheck'] ) ? '' : 'on';
		$instance['timestamp']    = empty( $new_instance['timestamp'] ) ? '' : 'on';
		$instance['addtext']      = sanitize_text_field( $new_instance['addtext'] ?? '' );

		return $instance;
	}

	public function widget( $args, $instance ) {
		$instance     = is_array( $instance ) ? $instance : array();
		$unit         = empty( $instance['unit'] ) ? '' : 'µg/m³';
		$addtextcheck = ! empty( $instance['addtextcheck'] );
		$timestamp    = ! empty( $instance['timestamp'] );

		$p1g = 50; // EU threshold PM10.
		$p2g = 20; // EU threshold PM2.5.

		$red    = 'A30303';
		$yellow = 'F4EC00';
		$green  = '03A350';

		$p1arr = $this->Gradient3( $green, $yellow, $red, $p1g + 1 );
		$p2arr = $this->Gradient3( $green, $yellow, $red, $p2g + 1 );

		echo $args['before_widget'] ?? ''; // phpcs:ignore WordPress.Security.EscapeOutput -- markup from the theme.
		$title = apply_filters( 'widget_title', $instance['title'] ?? '', $instance, $this->id_base );
		if ( $title ) {
			echo ( $args['before_title'] ?? '' ) . esc_html( $title ) . ( $args['after_title'] ?? '' ); // phpcs:ignore WordPress.Security.EscapeOutput
		}

		$v1    = 0;
		$v2    = 0;
		$count = 0;
		$tstmp = 0;

		foreach ( lda_get_sensors( $instance ) as $sensor ) {
			$sensordata = lda_average_values( $sensor );
			if ( isset( $sensordata['P1'], $sensordata['P2'] ) ) {
				if ( ! empty( $sensordata['timestamp'] ) ) {
					// The API delivers UTC.
					$tstmp = strtotime( $sensordata['timestamp'] . ' UTC' );
				}
				$v1 += $sensordata['P1'];
				$v2 += $sensordata['P2'];
				$count++;
			}
		}

		if ( $count > 0 ) {
			$ampelvalue1 = $v1 / $count;
			$ampelvalue2 = $v2 / $count;

			$ampelcol1 = (int) min( max( round( $ampelvalue1 ), 0 ), $p1g );
			$ampelcol2 = (int) min( max( round( $ampelvalue2 ), 0 ), $p2g );

			$fill1 = $p1arr[ $ampelcol1 ] ?? $red;
			$fill2 = $p2arr[ $ampelcol2 ] ?? $red;

			if ( round( $ampelvalue1, 1 ) >= $p1g || round( $ampelvalue2, 1 ) >= $p2g ) {
				$bordercol = $red;
			} else {
				$bordercol = '000';
			}
			?>
			<div class="feinstaubampel" style="margin: auto">
				<svg version="1.1" xmlns="http://www.w3.org/2000/svg" width="173" height="153" viewBox="-5 -5 170 148.56406460551017">
					<path fill="#<?php echo esc_attr( $bordercol ); ?>" d="M-5 69.28203230275508L38 -5L122 -5L165 69.28203230275508L122 143.56406460551017L38 143.56406460551017Z"></path>
					<path fill="#<?php echo esc_attr( $fill1 ); ?>" d="M0 69.28203230275508L40 0L120 0L160 69.28203230275508L120 138.56406460551017L40 138.56406460551017Z"></path>
					<path fill="#<?php echo esc_attr( $fill2 ); ?>" d="M0 69.28203230275508L160 69.28203230275508L120 138.56406460551017L40 138.56406460551017Z"></path>
					<line x1="0" y1="69" x2="160" y2="69" style="stroke:#<?php echo esc_attr( $bordercol ); ?>;stroke-width:3" />
					<text x="80" y="15" fill="black" text-anchor="middle" style="font-size:12px;" fill-opacity="0.5">PM10 <?php echo esc_html( $unit ); ?></text>
					<text x="80" y="132" fill="black" text-anchor="middle" style="font-size:12px;" fill-opacity="0.5">PM2.5 <?php echo esc_html( $unit ); ?></text>
					<text x="80" y="55" fill="black" text-anchor="middle" style="font-size:28px;font-weight:bold;"><?php echo esc_html( round( $ampelvalue1, 1 ) ); ?></text>
					<text x="80" y="105" fill="black" text-anchor="middle" style="font-size:28px;font-weight:bold;"><?php echo esc_html( round( $ampelvalue2, 1 ) ); ?></text>
				</svg>
				<?php
				if ( $addtextcheck && ! empty( $instance['addtext'] ) ) {
					echo '<p>' . esc_html( $instance['addtext'] ) . '</p>';
				}
				if ( $timestamp && $tstmp ) {
					// wp_date() uses the time zone from the WordPress settings.
					echo '<p class="la-timestamp">' . esc_html( wp_date( 'd.m. H:i', $tstmp ) ) . '</p>';
				}
				?>
			</div>
			<?php
		} else {
			echo '<p class="la-nodata">' . esc_html__( 'No PM Data', LDA_TEXTDOMAIN ) . '</p>';
		}

		echo $args['after_widget'] ?? ''; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/** Kept for backwards compatibility. */
	public function getData( $sensor ) {
		return $sensor instanceof Sensor ? lda_average_values( $sensor ) : array();
	}

	public function Gradient3( $from, $to1, $to2, $steps ) {
		$half = max( 2, (int) floor( $steps / 2 ) );
		$arr1 = $this->Gradient( $from, $to1, $half );
		$arr2 = $this->Gradient( $to1, $to2, $half );
		return array_merge( $arr1, $arr2 );
	}

	public function Gradient( $HexFrom, $HexTo, $ColorSteps ) {
		$ColorSteps = max( 2, (int) $ColorSteps );

		$from = array(
			'r' => hexdec( substr( $HexFrom, 0, 2 ) ),
			'g' => hexdec( substr( $HexFrom, 2, 2 ) ),
			'b' => hexdec( substr( $HexFrom, 4, 2 ) ),
		);
		$to   = array(
			'r' => hexdec( substr( $HexTo, 0, 2 ) ),
			'g' => hexdec( substr( $HexTo, 2, 2 ) ),
			'b' => hexdec( substr( $HexTo, 4, 2 ) ),
		);

		$colors = array();
		for ( $i = 0; $i <= $ColorSteps; $i++ ) {
			$hex = '';
			foreach ( array( 'r', 'g', 'b' ) as $c ) {
				$step  = ( $from[ $c ] - $to[ $c ] ) / ( $ColorSteps - 1 );
				$value = (int) floor( $from[ $c ] - ( $step * $i ) );
				$value = min( 255, max( 0, $value ) );
				$hex  .= sprintf( '%02x', $value );
			}
			$colors[] = $hex;
		}
		return $colors;
	}
}


class LuftdatenWidget extends WP_Widget {

	public function __construct() {
		parent::__construct(
			false,
			__( 'Luftdaten Live Widget', LDA_TEXTDOMAIN ),
			array( 'description' => __( 'Shows the live values of sensor.community sensors.', LDA_TEXTDOMAIN ) )
		);
	}

	public function form( $instance ) {
		// Do not use wp_parse_args(): array_merge() would renumber the sensor keys.
		$instance = (array) $instance + array( 'title' => '', 'neuersensor' => '' );
		?>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>"><?php esc_html_e( 'Widget Titel', LDA_TEXTDOMAIN ); ?></label>
			<input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'title' ) ); ?>" type="text" value="<?php echo esc_attr( $instance['title'] ); ?>" />
		</p>

		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'neuersensor' ) ); ?>"><?php esc_html_e( 'Sensor IDs Kommagetrennt', LDA_TEXTDOMAIN ); ?></label>
			<input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'neuersensor' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'neuersensor' ) ); ?>" type="text" value="<?php echo esc_attr( $instance['neuersensor'] ); ?>" />
		</p>
		<?php
		foreach ( lda_get_sensors( $instance ) as $sensor ) {
			$this->printBackend( $sensor->items, $sensor->id );
		}
		return '';
	}

	public function update( $new_instance, $old_instance ) {
		return lda_update_instance( $new_instance, $old_instance );
	}

	public function widget( $args, $instance ) {
		$instance = is_array( $instance ) ? $instance : array();

		echo $args['before_widget'] ?? ''; // phpcs:ignore WordPress.Security.EscapeOutput
		$title = apply_filters( 'widget_title', $instance['title'] ?? '', $instance, $this->id_base );
		if ( $title ) {
			echo ( $args['before_title'] ?? '' ) . esc_html( $title ) . ( $args['after_title'] ?? '' ); // phpcs:ignore WordPress.Security.EscapeOutput
		}

		foreach ( lda_get_sensors( $instance ) as $sensor ) {
			$this->printData( $sensor );
		}

		echo $args['after_widget'] ?? ''; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	public function printBackend( $items, $id ) {
		if ( ! is_array( $items ) ) {
			return;
		}
		foreach ( $items as $key => $value ) {
			$field = $id . '_' . $key;
			?>
			<p>
				<label for="<?php echo esc_attr( $this->get_field_id( $field ) ); ?>">
					<?php
					/* translators: %s: value type, e.g. P1 or temperature */
					echo esc_html( sprintf( __( 'Label %s', LDA_TEXTDOMAIN ), $key ) );
					?>
				</label>
				<input class="widefat" id="<?php echo esc_attr( $this->get_field_id( $field ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( $field ) ); ?>" type="text" value="<?php echo esc_attr( $value ); ?>" />
			</p>
			<?php
		}
	}

	public function printData( $sensor ) {
		if ( ! $sensor instanceof Sensor ) {
			return;
		}

		$v  = lda_average_values( $sensor );
		unset( $v['timestamp'] );
		$id = sanitize_html_class( (string) $sensor->id );

		echo '<div id="' . esc_attr( $id ) . '-name">' . esc_html( $sensor->items['name'] ?? ( 'Sensor ' . $sensor->id ) ) . '</div><ul>';

		foreach ( $v as $key => $value ) {
			if ( 'pressure' === $key ) {
				$value = $value / 100;
			}
			$label = $sensor->items[ trim( $key ) ] ?? $key;
			echo '<li id="' . esc_attr( $id . '-' . $key ) . '">' . esc_html( $label . ': ' . round( $value, 1 ) . $this->getUnit( $key ) ) . '</li>';
		}

		echo '</ul>';
	}

	public function getUnit( $key ) {
		switch ( $key ) {
			case 'P1':
			case 'P2':
				return 'µg/m³';
			case 'temperature':
				return '°C';
			case 'humidity':
				return '%';
			case 'pressure':
				return 'hPa';
		}
		return '';
	}
}


class Sensor {
	public $id    = 0;
	public $items = array();
	public $pos   = array();
	public $valid = 0;

	/**
	 * PHP 8 no longer treats a method named like the class as constructor,
	 * so all sensors got the default ID. This is the real constructor now.
	 *
	 * @param int|string|null $sensorid Sensor ID.
	 */
	public function __construct( $sensorid = null ) {
		if ( null !== $sensorid && '' !== $sensorid ) {
			$this->init( $sensorid );
		}
	}

	/** Kept for backwards compatibility with old code calling $sensor->Sensor( $id ). */
	public function Sensor( $sensorid ) {
		$this->init( $sensorid );
	}

	public function init( $sensorid ) {
		$this->id             = absint( $sensorid );
		$this->items          = array( 'name' => 'Sensor ' . $this->id );
		$this->pos            = array();
		$this->valid          = 0;
		$results              = $this->fetchJson();

		if ( is_array( $results ) && isset( $results[0] ) ) {
			if ( isset( $results[0]->sensordatavalues ) && is_array( $results[0]->sensordatavalues ) ) {
				foreach ( $results[0]->sensordatavalues as $values ) {
					if ( isset( $values->value_type ) ) {
						$this->items[ $values->value_type ] = $values->value_type;
					}
				}
			}
			if ( isset( $results[0]->location ) ) {
				foreach ( (array) $results[0]->location as $key => $value ) {
					$this->pos[ $key ] = $value;
				}
			}
			$this->valid = 1;
		}
	}

	public function updateItem( $key, $value ) {
		$this->items[ $key ] = $value;
	}

	/**
	 * Get the latest data from sensor.community (cached for 120 seconds).
	 *
	 * @return array|false|null
	 */
	public function fetchJson() {
		$id = absint( $this->id );
		if ( ! $id ) {
			return false;
		}

		$cache_key = 'LuftdatenJSON2-' . $id;
		$body      = get_transient( $cache_key );

		if ( false === $body ) {
			$request = wp_remote_get(
				'https://data.sensor.community/airrohr/v1/sensor/' . $id . '/',
				array( 'timeout' => 10 )
			);

			if ( is_wp_error( $request ) || 200 !== (int) wp_remote_retrieve_response_code( $request ) ) {
				return false;
			}

			$body = wp_remote_retrieve_body( $request );
			set_transient( $cache_key, $body, 120 );
		}

		return json_decode( $body );
	}
}


// Register widgets.
function lda_register_widgets() {
	register_widget( 'LuftdatenAmpel' );
	register_widget( 'LuftdatenWidget' );
}
add_action( 'widgets_init', 'lda_register_widgets' );


// Shortcodes.

/**
 * Build a widget instance from shortcode attributes and render the widget.
 */
function lda_render_widget_shortcode( $widget_name, $atts, $default_title ) {
	$atts = shortcode_atts(
		array(
			'title'     => $default_title,
			'sensorids' => '',
		),
		$atts
	);

	$instance = array( 'title' => sanitize_text_field( $atts['title'] ) );
	foreach ( lda_parse_sensor_ids( $atts['sensorids'] ) as $id ) {
		$instance[ $id ] = new Sensor( $id );
	}

	ob_start();
	the_widget( $widget_name, $instance );
	return ob_get_clean();
}

// [feinstaublive title="Titel" sensorIDs="260,262"]
function feinstaublive( $atts ) {
	return lda_render_widget_shortcode( 'LuftdatenWidget', $atts, 'Feinstaub Live Info' );
}
add_shortcode( 'feinstaublive', 'feinstaublive' );

// [feinstaubampel title="Titel" sensorIDs="260"]
function feinstaubampel( $atts ) {
	return lda_render_widget_shortcode( 'LuftdatenAmpel', $atts, 'Feinstaubampel' );
}
add_shortcode( 'feinstaubampel', 'feinstaubampel' );

// [feinstaubkarte sensorIDs="255,260,262" zoom="13"]
function feinstaubkarte( $atts ) {
	$raw  = is_array( $atts ) ? $atts : array();
	$atts = shortcode_atts(
		array(
			'title'     => 'Feinstaubkarte',
			'sensorids' => '',
			'zoom'      => 11,
		),
		$atts
	);

	$output = '';

	// Hint for "wrong ticks" copied from the WordPress editor.
	foreach ( $raw as $value ) {
		if ( is_string( $value ) && ( false !== strpos( $value, '“' ) || false !== strpos( $value, '″' ) || false !== strpos( $value, '”' ) ) ) {
			$output .= '<p>' . esc_html__( 'Please check your shortcode for wrong ticks!', LDA_TEXTDOMAIN ) . '</p>';
			break;
		}
	}

	$lons = 0;
	$lats = 0;
	$k    = 0;

	foreach ( lda_parse_sensor_ids( $atts['sensorids'] ) as $id ) {
		$sensor = new Sensor( $id );
		if ( $sensor->valid && isset( $sensor->pos['longitude'], $sensor->pos['latitude'] ) ) {
			$lons += (float) $sensor->pos['longitude'];
			$lats += (float) $sensor->pos['latitude'];
			$k++;
		}
	}

	$zoom = min( 18, max( 1, absint( $atts['zoom'] ) ) );

	if ( 0 === $k ) {
		return $output . '<p>' . esc_html__( 'Sorry, no valid sensors :(', LDA_TEXTDOMAIN ) . '</p>';
	}

	$src = sprintf( 'https://maps.sensor.community/#%d/%F/%F', $zoom, $lats / $k, $lons / $k );

	return $output . '<iframe id="feinstaubkarte" title="' . esc_attr( $atts['title'] ) . '" style="width:90%;height:500px;margin:auto;" loading="lazy" src="' . esc_url( $src ) . '"></iframe>';
}
add_shortcode( 'feinstaubkarte', 'feinstaubkarte' );
