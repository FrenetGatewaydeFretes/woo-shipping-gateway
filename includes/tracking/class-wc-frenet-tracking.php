<?php
/**
 * Tracking of Frenet shipments and the order status that follows it.
 *
 * @package woo-shipping-gateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * Tracking of Frenet shipments: codes per order (from bought labels or typed by hand), hourly sync
 * with POST /tracking/trackinginfo, the Frenet status flow fed by the latest event (WC_Frenet_Status_Flow),
 * status e-mails and bulk import of codes.
 *
 * Order meta (HPOS-safe, always through WC_Order):
 *   _frenet_tracking_code    tracking number (also written by the labels service)
 *   _frenet_service_code     Frenet ServiceCode (labels service, else the FRENET_<code> rate)
 *   _frenet_tracking_events  [ [date, location, description, type], ... ] oldest first
 *   _frenet_tracking_url     public tracking page returned by Frenet
 *   _frenet_tracking_synced  timestamp of the last sync that changed something
 *   _frenet_tracking_done    code whose package reached its end (delivered, returned or lost): no more checks
 *
 * The code and the link are written through WC_Frenet_Tracking_Meta, which keeps frenet_tracking_code and
 * frenet_tracking_url equal to them.
 *
 * The time of every check is kept apart (transient wc_frenet_tracking_checked_<order id>), so a check
 * that finds nothing new does not save the order.
 */
class WC_Frenet_Tracking {

	const CRON        = 'woocommerce_frenet_tracking_sync';
	const GROUP       = 'woo-shipping-gateway';
	const SCHEDULE    = 'woocommerce_frenet_tracking_schedule';
	const BATCH       = 50;
	const ADMIN_BATCH = 10;
	const CURSOR      = 'woocommerce_frenet_tracking_cursor';
	const CHECKED     = 'wc_frenet_tracking_checked_';
	const DONE        = '_frenet_tracking_done';
	const ENDED       = array( 'frenet-delivered', 'frenet-returning', 'frenet-lost' );
	const PUBLIC_PAGE = 'https://rastreio.frenet.com.br/';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( self::CRON, array( __CLASS__, 'cron_sync' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ), 20 );
		add_filter( 'woocommerce_email_classes', array( __CLASS__, 'emails' ) );
		// Slugs only: this runs on plugins_loaded, and translating here would load the text domain too early (WP 6.7+).
		foreach ( WC_Frenet_Order_Statuses::slugs() as $slug ) {
			$status = WC_Frenet_Order_Statuses::without_prefix( $slug );
			// WooCommerce loads the mailer on demand: load it when one of our statuses is set.
			add_action(
				'woocommerce_order_status_' . $status,
				function ( $order_id ) use ( $status ) {
					if ( ! WC_Frenet_Status_Flow::quiet() ) {
						WC()->mailer();
						/**
						 * Sends the e-mail of a Frenet status (WC_Frenet_Email_Status), e.g. wc_frenet_status_email_frenet-delivered.
						 *
						 * @since 3.0.0
						 * @param int $order_id Order id.
						 */
						do_action( 'wc_frenet_status_email_' . $status, $order_id );
					}
				}
			);
		}
	}

	/**
	 * Keeps the hourly runs in line with the settings: the tracking check while it is on, the step after the delivery
	 * while the automatic status is on.
	 *
	 * @return void
	 */
	public static function schedule() {
		self::keep( self::CRON, WC_Frenet_Labels_Settings::on( 'tracking_sync' ), self::SCHEDULE );
		self::keep( WC_Frenet_After_Delivery::CRON, WC_Frenet_Status_Flow::on(), WC_Frenet_After_Delivery::SCHEDULE );
	}

	/**
	 * Creates or removes an hourly run: an Action Scheduler action when WooCommerce ships it, else a WP-Cron event. The
	 * Action Scheduler queue is checked at most once an hour or when the setting changes.
	 *
	 * @param string $hook   Hook of the run.
	 * @param bool   $on     Whether the run must exist.
	 * @param string $option Option that remembers the last check of the queue.
	 * @return void
	 */
	private static function keep( $hook, $on, $option ) {
		if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
			$next = wp_next_scheduled( $hook );
			if ( $on && ! $next ) {
				wp_schedule_event( time() + 300, 'hourly', $hook );
			} elseif ( ! $on && $next ) {
				wp_clear_scheduled_hook( $hook );
			}
			return;
		}
		if ( ! did_action( 'action_scheduler_init' ) ) {
			return;
		}
		$state = $on ? 'on' : 'off';
		$last  = get_option( $option );
		if ( is_array( $last ) && ( $last['state'] ?? '' ) === $state && (int) ( $last['time'] ?? 0 ) > time() - HOUR_IN_SECONDS ) {
			return;
		}
		if ( wp_next_scheduled( $hook ) ) {
			wp_clear_scheduled_hook( $hook );
		}
		$has = as_has_scheduled_action( $hook, array(), self::GROUP );
		if ( $on && ! $has ) {
			as_schedule_recurring_action( time(), HOUR_IN_SECONDS, $hook, array(), self::GROUP );
		} elseif ( ! $on && $has ) {
			as_unschedule_all_actions( $hook, array(), self::GROUP );
		}
		update_option(
			$option,
			array(
				'state' => $state,
				'time'  => time(),
			),
			true
		);
	}

	/**
	 * Registers the tracking e-mail and one e-mail per listed Frenet status (editable in WooCommerce > Settings >
	 * Emails). Only the ones a customer usually waits for start on; "Delayed" goes to the store.
	 *
	 * @param array<string, WC_Email> $emails E-mails.
	 * @return array<string, WC_Email>
	 */
	public static function emails( $emails ) {
		require_once __DIR__ . '/emails/class-wc-frenet-email-tracking.php';
		require_once __DIR__ . '/emails/class-wc-frenet-email-status.php';
		require_once __DIR__ . '/emails/class-wc-frenet-email-timeline.php';
		$emails['WC_Frenet_Email_Tracking'] = new WC_Frenet_Email_Tracking();
		foreach ( WC_Frenet_Order_Statuses::listed() as $slug ) {
			$status = WC_Frenet_Order_Statuses::without_prefix( $slug );
			$name   = str_replace( 'frenet-', '', $status );
			require_once __DIR__ . '/emails/statuses/class-wc-frenet-email-status-' . $name . '.php';
			$class            = 'WC_Frenet_Email_Status_' . ucfirst( $name );
			$emails[ $class ] = new $class( $status, in_array( $slug, WC_Frenet_Order_Statuses::MAIL_ON, true ) ? 'yes' : 'no' );
		}
		return $emails;
	}

	/* ------------------------------------------------------------------ data */

	/**
	 * Frenet ServiceCode of the order's shipping line ("FRENET_03298" → "03298"), or ''.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function service_from_rate( WC_Order $order ) {
		foreach ( $order->get_shipping_methods() as $item ) {
			$id = (string) $item->get_meta( 'FRENET_ID' );
			if ( 0 === strpos( $id, 'FRENET_' ) ) {
				return substr( $id, 7 );
			}
		}
		return '';
	}

	/**
	 * Tracking data of an order.
	 *
	 * @param WC_Order $order Order.
	 * @return array{code: string, service: string, events: array<int, array<string, string>>, url: string, synced: int}
	 */
	public static function get( WC_Order $order ) {
		$service = (string) $order->get_meta( '_frenet_service_code' );
		$events  = $order->get_meta( '_frenet_tracking_events' );
		return array(
			'code'    => (string) $order->get_meta( '_frenet_tracking_code' ),
			'service' => '' !== $service ? $service : self::service_from_rate( $order ),
			'events'  => is_array( $events ) ? $events : array(),
			'url'     => (string) $order->get_meta( '_frenet_tracking_url' ),
			'synced'  => self::checked_at( $order ),
		);
	}

	/**
	 * Rastreio Frenet page of the order (https://rastreio.frenet.com.br/{carrier code}/{tracking code}), only while Frenet
	 * labels are on and the tracking code is the one of a live Frenet label. A code typed by hand or imported (label bought
	 * elsewhere) has none.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function link( WC_Order $order ) {
		$code = (string) $order->get_meta( '_frenet_tracking_code' );
		if ( '' === $code || ! WC_Frenet_Labels_Settings::on( 'enabled' ) || (string) $order->get_meta( '_frenet_label_tracking' ) !== $code || ! WC_Frenet_Labels_Service::has_shipment( $order ) ) {
			return '';
		}
		$carrier = self::carrier_in( (string) $order->get_meta( '_frenet_tracking_url' ), $code );
		return '' !== $carrier ? self::PUBLIC_PAGE . $carrier . '/' . rawurlencode( $code ) : '';
	}

	/**
	 * Carrier code of a Rastreio Frenet address that points to the given tracking code.
	 *
	 * @param string $url  Address stored from the label or the tracking check.
	 * @param string $code Tracking code.
	 * @return string Carrier code in upper case ('' when the address is not a Rastreio Frenet page of that code).
	 */
	public static function carrier_in( $url, $code ) {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || wp_parse_url( self::PUBLIC_PAGE, PHP_URL_HOST ) !== strtolower( (string) ( $parts['host'] ?? '' ) ) ) {
			return '';
		}
		return preg_match( '#^/([A-Za-z]{2,10})/' . preg_quote( (string) $code, '#' ) . '/?$#', (string) ( $parts['path'] ?? '' ), $m ) ? strtoupper( $m[1] ) : '';
	}

	/**
	 * Whether the tracking page returned by the check replaces the stored one. A Rastreio Frenet page of the code (from
	 * the label) is never replaced by an address without the carrier, which would drop the link to the customer.
	 *
	 * @param string $stored Stored tracking page.
	 * @param string $url    Tracking page returned by the check.
	 * @param string $code   Tracking code.
	 * @return bool
	 */
	private static function replaces_url( $stored, $url, $code ) {
		return '' !== $url && $url !== $stored && ( '' !== self::carrier_in( $url, $code ) || '' === self::carrier_in( $stored, $code ) );
	}

	/**
	 * When the current tracking code of the order was last checked with Frenet.
	 *
	 * @param WC_Order $order Order.
	 * @return int Timestamp (0 if never).
	 */
	public static function checked_at( WC_Order $order ) {
		$checked = get_transient( self::CHECKED . $order->get_id() );
		$time    = is_array( $checked ) && (string) ( $checked['code'] ?? '' ) === (string) $order->get_meta( '_frenet_tracking_code' ) ? (int) ( $checked['time'] ?? 0 ) : 0;
		return max( $time, (int) $order->get_meta( '_frenet_tracking_synced' ) );
	}

	/**
	 * Normalizes a tracking code: letters and digits, upper case.
	 *
	 * @param string $code Raw code.
	 * @return string
	 */
	public static function clean_code( $code ) {
		return strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', (string) $code ) );
	}

	/**
	 * Saves a tracking code typed by hand or imported. On a new code: clears old events, adds a note,
	 * e-mails the customer ($notify) and moves the order to In transit through the status flow,
	 * without the status e-mail when $notify is false.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $code   Tracking code ('' removes it).
	 * @param bool     $notify E-mail the customer.
	 * @return string The saved code.
	 */
	public static function set_code( WC_Order $order, $code, $notify = true ) {
		$code = self::clean_code( $code );
		$old  = (string) $order->get_meta( '_frenet_tracking_code' );
		if ( '' === $code ) {
			foreach ( array( '_frenet_tracking_code', '_frenet_tracking_events', '_frenet_tracking_url', '_frenet_tracking_synced', self::DONE, WC_Frenet_Order_Statuses::LAST_MILE ) as $key ) {
				WC_Frenet_Tracking_Meta::delete( $order, $key );
			}
			$order->save();
			delete_transient( self::CHECKED . $order->get_id() );
			return '';
		}
		if ( $old === $code ) {
			return $code;
		}
		WC_Frenet_Tracking_Meta::update( $order, '_frenet_tracking_code', $code );
		if ( '' === (string) $order->get_meta( '_frenet_service_code' ) ) {
			$service = self::service_from_rate( $order );
			if ( '' !== $service ) {
				$order->update_meta_data( '_frenet_service_code', $service );
			}
		}
		$order->delete_meta_data( '_frenet_tracking_events' );
		WC_Frenet_Tracking_Meta::delete( $order, '_frenet_tracking_url' );
		$order->delete_meta_data( self::DONE );
		$order->delete_meta_data( WC_Frenet_Order_Statuses::LAST_MILE );
		/* translators: %s: tracking code */
		$order->add_order_note( sprintf( __( 'Tracking code added: %s', 'woo-shipping-gateway' ), $code ) );
		$order->save();
		WC_Frenet_Status_Flow::move( $order, WC_Frenet_Order_Statuses::without_prefix( WC_Frenet_Order_Statuses::TRANSIT ), __( 'Tracking code added.', 'woo-shipping-gateway' ), $notify );
		if ( $notify && WC_Frenet_Labels_Settings::on( 'tracking_email' ) ) {
			WC()->mailer();
			/**
			 * Sends the tracking code e-mail of an order (WC_Frenet_Email_Tracking).
			 *
			 * @since 3.0.0
			 * @param int $order_id Order id.
			 */
			do_action( 'wc_frenet_tracking_email', $order->get_id() );
		}
		return $code;
	}

	/**
	 * Fetches the events from Frenet, stores them and applies the automatic status.
	 *
	 * @param WC_Order $order Order.
	 * @return array{events: int, changed: bool, pending: bool, note: string}|WP_Error
	 */
	public static function sync( WC_Order $order ) {
		$t = self::get( $order );
		if ( '' === $t['code'] ) {
			return new WP_Error( 'frenet_no_code', __( 'This order has no tracking code.', 'woo-shipping-gateway' ) );
		}
		if ( '' === $t['service'] ) {
			return new WP_Error( 'frenet_no_service', __( 'This order was not shipped with a Frenet service, so Frenet cannot track it.', 'woo-shipping-gateway' ) );
		}
		$data = WC_Frenet_Labels_Api::tracking( $t['service'], $t['code'] );
		$now  = time();
		set_transient(
			self::CHECKED . $order->get_id(),
			array(
				'code' => $t['code'],
				'time' => $now,
			),
			MONTH_IN_SECONDS
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$events = self::events_from( $data );
		// Frenet answers HTTP 200 with "ErrorMessage" while the carrier has nothing yet ("não encontrado", "sem eventos"):
		// that is "no movement yet", not a failure. Any other message (wrong service code…) is kept as a note.
		$note  = $events ? '' : self::note_from( (string) ( WC_Frenet_Labels_Api::field( $data, 'ErrorMessage' ) ?? '' ) );
		$url   = esc_url_raw( (string) ( WC_Frenet_Labels_Api::field( $data, 'TrackingUrl' ) ?? '' ) );
		$dirty = $events !== $t['events'];
		if ( $dirty ) {
			$order->update_meta_data( '_frenet_tracking_events', $events );
		}
		if ( self::replaces_url( $t['url'], $url, $t['code'] ) ) {
			WC_Frenet_Tracking_Meta::update( $order, '_frenet_tracking_url', $url );
			$dirty = true;
		}
		if ( self::ended( $events ) && $t['code'] !== (string) $order->get_meta( self::DONE ) ) {
			$order->update_meta_data( self::DONE, $t['code'] );
			$dirty = true;
		}
		if ( $dirty ) {
			$order->update_meta_data( '_frenet_tracking_synced', (string) $now );
			$order->save();
		}
		$changed = false;
		if ( count( $events ) > count( $t['events'] ) ) {
			$changed = self::apply_status( $order, end( $events ) );
		}
		return array(
			'events'  => count( $events ),
			'changed' => $changed,
			'pending' => ! $events,
			'note'    => $note,
		);
	}

	/**
	 * Frenet "ErrorMessage" of a tracking answer without events: empty when it only says there is nothing yet.
	 * Pure: unit tested.
	 *
	 * @param string $message Frenet message.
	 * @return string Cleaned message worth showing, or ''.
	 */
	public static function note_from( $message ) {
		$message = trim( (string) $message );
		if ( '' === $message ) {
			return '';
		}
		foreach ( array( 'não encontrado', 'nao encontrado', 'not found', 'sem evento', 'nenhum evento', 'não há evento', 'aguardando postagem', 'ainda não' ) as $quiet ) {
			if ( false !== mb_stripos( $message, $quiet ) ) {
				return '';
			}
		}
		return WC_Frenet_Labels_Api::clean_error( $message );
	}

	/**
	 * Frenet TrackingEvents → stored events, oldest first. Pure: unit tested.
	 *
	 * @param array<string, mixed> $data Frenet answer.
	 * @return array<int, array{date: string, location: string, description: string, type: string}>
	 */
	public static function events_from( array $data ) {
		$events = array();
		foreach ( (array) ( $data['TrackingEvents'] ?? $data['trackingEvents'] ?? array() ) as $e ) {
			$e        = (array) $e;
			$events[] = array(
				'date'        => (string) ( $e['EventDateTime'] ?? $e['eventDateTime'] ?? '' ),
				'location'    => (string) ( $e['EventLocation'] ?? $e['eventLocation'] ?? '' ),
				'description' => (string) ( $e['EventDescription'] ?? $e['eventDescription'] ?? '' ),
				'type'        => (string) ( $e['EventType'] ?? $e['eventType'] ?? '' ),
			);
		}
		$keys = array();
		foreach ( $events as $i => $event ) {
			$keys[ $i ] = array( self::event_time( $event['date'] ), $i );
		}
		uksort(
			$events,
			function ( $a, $b ) use ( $keys ) {
				return $keys[ $a ] <=> $keys[ $b ];
			}
		);
		return array_values( $events );
	}

	/**
	 * Frenet dates come as "dd/mm/YYYY HH:ii", sometimes with seconds or without the time, or in ISO 8601.
	 *
	 * @param string $date Date.
	 * @return int Timestamp (0 if unknown).
	 */
	public static function event_time( $date ) {
		$parsed = self::parse_event_date( $date );
		return $parsed ? $parsed['date']->getTimestamp() : 0;
	}

	/**
	 * Frenet event date in the store's date and time formats, the wall clock Frenet sent; as received when unknown.
	 *
	 * @param string $date Date.
	 * @return string
	 */
	public static function event_date( $date ) {
		$zone   = wp_timezone();
		$parsed = self::parse_event_date( $date, $zone );
		if ( ! $parsed ) {
			return trim( (string) $date );
		}
		$format = get_option( 'date_format' ) . ( $parsed['timed'] ? ' ' . get_option( 'time_format' ) : '' );
		return (string) wp_date( $format, $parsed['date']->getTimestamp(), $zone );
	}

	/**
	 * Frenet event date as a DateTime, and whether it had the time.
	 *
	 * @param string            $date Date.
	 * @param DateTimeZone|null $zone Zone of a date without one; PHP's default when null.
	 * @return array{date: DateTime, timed: bool}|null
	 */
	private static function parse_event_date( $date, $zone = null ) {
		$date = trim( (string) $date );
		foreach ( array( '!d/m/Y H:i:s', '!d/m/Y H:i', '!d/m/Y' ) as $format ) {
			$d      = $zone ? DateTime::createFromFormat( $format, $date, $zone ) : DateTime::createFromFormat( $format, $date );
			$errors = DateTime::getLastErrors();
			if ( $d && ( ! $errors || ! ( $errors['warning_count'] + $errors['error_count'] ) ) ) {
				return array(
					'date'  => $d,
					'timed' => '!d/m/Y' !== $format,
				);
			}
		}
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?)?(Z|[+-]\d{2}:?\d{2})?$/', $date, $m ) ) {
			try {
				return array(
					'date'  => $zone ? new DateTime( $date, $zone ) : new DateTime( $date ),
					'timed' => ! empty( $m[1] ),
				);
			} catch ( Exception $e ) {
				return null;
			}
		}
		return null;
	}

	/**
	 * Latest event → Frenet status (without "wc-"). Pure: unit tested.
	 *
	 * Uses the Frenet EventType when present (0 posted, 1 in transit, 2 delay, 3 returned, 4 lost,
	 * 5 out for delivery, 9 delivered, 18 at the drop-off point) and Correios/carrier phrases otherwise.
	 * A package going back or delivered to the sender is returning, and "não (foi) entregue" is not a
	 * delivery. Anything unknown means in transit; '' (no change) while the label is not posted yet or
	 * the package waits at the drop-off point.
	 *
	 * @param array<string, string> $event Event.
	 * @return string
	 */
	public static function status_for_event( array $event ) {
		$type = trim( (string) ( $event['type'] ?? '' ) );
		$text = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) ( $event['description'] ?? '' ) ) : strtolower( (string) ( $event['description'] ?? '' ) );
		if ( '3' === $type || self::mentions( $text, array( 'ao remetente', 'devolvido', 'devolução', 'devolucao' ) ) ) {
			return 'frenet-returning';
		}
		if ( '4' === $type || self::mentions( $text, array( 'extraviado', 'extravio', 'objeto roubado' ) ) ) {
			return 'frenet-lost';
		}
		if ( '9' === $type ) {
			return 'frenet-delivered';
		}
		if ( '18' === $type ) {
			return '';
		}
		// Correios events before posting ("Etiqueta emitida - Aguardando postagem", "Etiqueta expirada") and of a cancelled
		// label ("Etiqueta cancelada pelo emissor", EventType 1 like a moving package, validated live 2026-10-28): no change.
		foreach ( array( 'etiqueta emitida', 'etiqueta expirada', 'etiqueta cancelada', 'aguardando postagem', 'prazo para postagem' ) as $needle ) {
			if ( false !== strpos( $text, $needle ) ) {
				return '';
			}
		}
		if ( false !== strpos( $text, 'entregue' ) && ! preg_match( '/n[ãa]o\s+(foi\s+)?entregue/iu', $text ) && false === strpos( $text, 'ponto de postagem' ) ) {
			return 'frenet-delivered';
		}
		if ( self::mentions( $text, array( 'aguardando retirada', 'disponível para retirada', 'disponivel para retirada' ) ) ) {
			return 'frenet-pickup';
		}
		if ( '5' === $type || self::mentions( $text, array( 'saiu para entrega' ) ) ) {
			return 'frenet-delivering';
		}
		if ( '2' === $type || self::mentions( $text, array( 'atraso', 'atrasado' ) ) ) {
			return 'frenet-delayed';
		}
		if ( '0' === $type || self::mentions( $text, array( 'objeto postado', 'postado após', 'postado depois' ) ) ) {
			return 'frenet-posted';
		}
		return 'frenet-transit';
	}

	/**
	 * Whether a text contains one of the phrases.
	 *
	 * @param string   $text    Lower-case text.
	 * @param string[] $needles Phrases.
	 * @return bool
	 */
	private static function mentions( $text, array $needles ) {
		foreach ( $needles as $needle ) {
			if ( false !== strpos( $text, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the latest event ends the package's way (delivered, returned or lost): the hourly run stops checking it.
	 *
	 * @param array<int, array<string, string>> $events Events, oldest first.
	 * @return bool
	 */
	public static function ended( array $events ) {
		return $events && in_array( self::status_for_event( end( $events ) ), self::ENDED, true );
	}

	/**
	 * Moves the order to the status of the latest event through the status flow.
	 *
	 * @param WC_Order              $order Order.
	 * @param array<string, string> $event Latest event.
	 * @return bool Whether the status changed.
	 */
	private static function apply_status( WC_Order $order, array $event ) {
		$status = self::status_for_event( $event );
		if ( '' === $status ) {
			return false;
		}
		/* translators: %s: tracking event description */
		return WC_Frenet_Status_Flow::move( $order, $status, sprintf( __( 'Tracking: %s', 'woo-shipping-gateway' ), $event['description'] ) );
	}

	/**
	 * One page of the orders with a tracking code that are not finished yet and whose package has not ended, oldest
	 * first.
	 *
	 * @param int $limit  Max orders.
	 * @param int $offset Orders to skip.
	 * @return array{orders: array<int, WC_Order>, total: int}
	 */
	public static function open_orders( $limit = self::BATCH, $offset = 0 ) {
		$found = WC_Frenet_Order_Query::find(
			array(
				'limit'    => (int) $limit,
				'offset'   => (int) $offset,
				'paginate' => true,
				'status'   => WC_Frenet_Status_Flow::open_statuses(),
				'orderby'  => 'date ID',
				'order'    => 'ASC',
			),
			array(
				'relation' => 'AND',
				array(
					'key'     => '_frenet_tracking_code',
					'compare' => 'EXISTS',
				),
				array(
					'key'     => self::DONE,
					'compare' => 'NOT EXISTS',
				),
			)
		);
		return array(
			'orders' => (array) $found->orders,
			'total'  => (int) $found->total,
		);
	}

	/**
	 * Syncs one page of open orders. The next offset leaves out the orders that are finished now, so the next
	 * page starts right after this one.
	 *
	 * @param int $offset Orders to skip.
	 * @param int $limit  Max orders.
	 * @return array{synced: int, changed: int, pending: int, errors: int, offset: int, total: int, remaining: int, done: bool}
	 */
	public static function sync_batch( $offset, $limit ) {
		$offset = max( 0, (int) $offset );
		$page   = self::open_orders( $limit, $offset );
		$out    = array(
			'synced'  => 0,
			'changed' => 0,
			'pending' => 0,
			'errors'  => 0,
		);
		$open   = 0;
		$still  = WC_Frenet_Status_Flow::open_statuses();
		foreach ( $page['orders'] as $order ) {
			$r     = self::sync( $order );
			$open += $order->has_status( $still ) && '' === (string) $order->get_meta( self::DONE ) ? 1 : 0;
			if ( is_wp_error( $r ) ) {
				++$out['errors'];
				continue;
			}
			++$out['synced'];
			$out['changed'] += $r['changed'] ? 1 : 0;
			$out['pending'] += $r['pending'] ? 1 : 0;
		}
		$remaining = max( 0, $page['total'] - $offset - count( $page['orders'] ) );
		return $out + array(
			'offset'    => $offset + $open,
			'total'     => $page['total'],
			'remaining' => $remaining,
			'done'      => count( $page['orders'] ) < (int) $limit || 0 === $remaining,
		);
	}

	/**
	 * "Update all now", one short request at a time: up to ADMIN_BATCH orders from $offset. The answer says where the
	 * next request starts and whether anything is left.
	 *
	 * @param int $offset Orders to skip (the "offset" of the previous answer; 0 to start).
	 * @return array{synced: int, changed: int, pending: int, errors: int, offset: int, total: int, remaining: int, done: bool}
	 */
	public static function sync_now( $offset = 0 ) {
		return self::sync_batch( $offset, self::ADMIN_BATCH );
	}

	/**
	 * Hourly run: the next page of open orders, round-robin, so every order gets its turn however many there are.
	 *
	 * @return array{synced: int, changed: int, pending: int, errors: int, offset: int, total: int, remaining: int, done: bool}
	 */
	public static function cron_sync() {
		$offset = (int) get_option( self::CURSOR, 0 );
		$out    = self::sync_batch( $offset, self::BATCH );
		if ( $offset > 0 && 0 === $out['synced'] + $out['errors'] ) {
			$out = self::sync_batch( 0, self::BATCH );
		}
		update_option( self::CURSOR, $out['done'] ? 0 : $out['offset'], false );
		WC_Frenet_Order_Statuses::refresh_kept();
		WC_Frenet_Labels_Api::log( sprintf( 'Tracking sync: %d synced, %d status changes, %d without events yet, %d errors.', $out['synced'], $out['changed'], $out['pending'], $out['errors'] ), $out['errors'] ? 'warning' : 'info' );
		return $out;
	}

	/* ------------------------------------------------------------------ bulk import */

	/**
	 * Parses pasted lines "order;code" (also "," or tab). Pure: unit tested.
	 *
	 * @param string $text Pasted text.
	 * @return array{rows: array<int, array{line: int, order: string, code: string}>, invalid: array<int, int>}
	 */
	public static function parse_lines( $text ) {
		$rows    = array();
		$invalid = array();
		$lines   = preg_split( '/\r\n|\r|\n/', (string) $text );
		foreach ( (array) $lines as $i => $line ) {
			$line = trim( (string) $line );
			if ( '' === $line ) {
				continue;
			}
			$parts = preg_split( '/\s*[;,\t]\s*/', $line );
			$order = ltrim( trim( (string) ( $parts[0] ?? '' ) ), '#' );
			$code  = self::clean_code( (string) ( $parts[1] ?? '' ) );
			if ( ! preg_match( '/^\d+$/', $order ) || strlen( $code ) < 8 || strlen( $code ) > 40 ) {
				if ( 0 === $i && ! preg_match( '/\d{3,}/', $line ) ) {
					continue; // Header row such as "pedido;codigo".
				}
				$invalid[] = $i + 1;
				continue;
			}
			$rows[] = array(
				'line'  => $i + 1,
				'order' => $order,
				'code'  => $code,
			);
		}
		return array(
			'rows'    => $rows,
			'invalid' => $invalid,
		);
	}

	/**
	 * What the import would do, line by line, without changing anything.
	 *
	 * @param string $text Pasted text.
	 * @return array{rows: array<int, array<string, mixed>>, invalid: array<int, int>, apply: int}
	 */
	public static function preview( $text ) {
		$parsed = self::parse_lines( $text );
		$out    = array();
		$apply  = 0;
		$seen   = array();
		foreach ( $parsed['rows'] as $row ) {
			$order  = wc_get_order( (int) $row['order'] );
			$result = 'add';
			if ( ! $order instanceof WC_Order ) {
				$result = 'not_found';
			} elseif ( isset( $seen[ $row['order'] ] ) ) {
				$result = 'duplicate';
			} elseif ( (string) $order->get_meta( '_frenet_tracking_code' ) === $row['code'] ) {
				$result = 'same';
			} elseif ( '' !== (string) $order->get_meta( '_frenet_tracking_code' ) ) {
				$result = 'replace';
			}
			$seen[ $row['order'] ] = true;
			if ( in_array( $result, array( 'add', 'replace' ), true ) ) {
				++$apply;
			}
			$out[] = $row + array(
				'result'  => $result,
				'current' => $order instanceof WC_Order ? (string) $order->get_meta( '_frenet_tracking_code' ) : '',
				'status'  => $order instanceof WC_Order ? wc_get_order_status_name( $order->get_status() ) : '',
				'url'     => $order instanceof WC_Order ? $order->get_edit_order_url() : '',
			);
		}
		return array(
			'rows'    => $out,
			'invalid' => $parsed['invalid'],
			'apply'   => $apply,
		);
	}

	/**
	 * Applies the import (only "add" and "replace" lines).
	 *
	 * @param string $text   Pasted text.
	 * @param bool   $notify E-mail each customer.
	 * @return array{applied: int, skipped: int}
	 */
	public static function import( $text, $notify ) {
		$preview = self::preview( $text );
		$applied = 0;
		foreach ( $preview['rows'] as $row ) {
			if ( ! in_array( $row['result'], array( 'add', 'replace' ), true ) ) {
				continue;
			}
			$order = wc_get_order( (int) $row['order'] );
			if ( $order instanceof WC_Order ) {
				self::set_code( $order, $row['code'], $notify );
				++$applied;
			}
		}
		return array(
			'applied' => $applied,
			'skipped' => count( $preview['rows'] ) - $applied,
		);
	}
}
