<?php
/**
 * Zibal Gateway for Easy Digital Downloads.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'EDD_Zibal_Gateway' ) ) :

class EDD_Zibal_Gateway {
	/**
	 * Gateway keyname.
	 *
	 * @var string
	 */
	public $keyname = 'zibal';

	/**
	 * Register gateway hooks.
	 */
	public function __construct() {
		add_filter( 'edd_payment_gateways', array( $this, 'add' ) );
		add_action( $this->format( 'edd_{key}_cc_form' ), array( $this, 'cc_form' ) );
		add_action( $this->format( 'edd_gateway_{key}' ), array( $this, 'process' ) );
		add_action( $this->format( 'edd_verify_{key}' ), array( $this, 'verify' ) );
		add_filter( 'edd_settings_gateways', array( $this, 'settings' ) );

		add_action( 'edd_payment_receipt_after', array( $this, 'receipt' ) );
		add_action( 'edd_view_order_details_totals_after', array( $this, 'admin_order_details' ) );
		add_action( 'edd_view_order_details_payment_meta_after', array( $this, 'admin_order_details' ) );
		add_action( 'add_meta_boxes', array( $this, 'add_legacy_payment_meta_box' ) );
		add_action( 'init', array( $this, 'listen' ) );
	}

	/**
	 * Add gateway to EDD.
	 *
	 * @param array $gateways Gateways array.
	 * @return array
	 */
	public function add( $gateways ) {
		global $edd_options;

		$gateways[ $this->keyname ] = array(
			'checkout_label' => ! empty( $edd_options['zibal_label'] ) ? sanitize_text_field( $edd_options['zibal_label'] ) : 'پرداخت آنلاین زیبال',
			'admin_label'    => 'زیبال',
		);

		return $gateways;
	}

	/**
	 * Zibal does not need a credit-card form.
	 */
	public function cc_form() {
		return;
	}

	/**
	 * Process payment and redirect customer to Zibal.
	 *
	 * @param array $purchase_data Purchase data.
	 * @return void
	 */
	public function process( $purchase_data ) {
		global $edd_options;

		$payment_id = $this->insert_payment( $purchase_data );

		if ( ! $payment_id ) {
			$selected_gateway = isset( $purchase_data['post_data']['edd-gateway'] )
				? $purchase_data['post_data']['edd-gateway']
				: $this->keyname;
			edd_set_error( 'zibal_payment_error', 'امکان ثبت سفارش برای اتصال به درگاه زیبال وجود ندارد.' );
			edd_send_back_to_checkout( '?payment-mode=' . rawurlencode( $selected_gateway ) );
			return;
		}

		$merchant = ! empty( $edd_options[ $this->keyname . '_merchant' ] ) ? sanitize_text_field( $edd_options[ $this->keyname . '_merchant' ] ) : '';
		if ( '' === $merchant ) {
			$this->add_zibal_order_log(
				$payment_id,
				'خطای تنظیمات زیبال',
				array(
					'context' => 'request',
					'message' => 'مرچنت‌کد زیبال تنظیم نشده است.',
				)
			);
			edd_update_payment_status( $payment_id, 'failed' );
			edd_set_error( 'zibal_merchant_error', 'امکان اتصال به درگاه پرداخت وجود ندارد. لطفا با پشتیبانی تماس بگیرید.' );
			edd_send_back_to_checkout();
			return;
		}

		$currency = isset( $edd_options['currency'] ) ? sanitize_text_field( (string) $edd_options['currency'] ) : '';
		$amount   = $this->amount_to_rial( $purchase_data['price'], $currency );
		$callback = add_query_arg(
			array(
				'verify_' . $this->keyname => '1',
				'payment_id'              => $payment_id,
			),
			get_permalink( $edd_options['success_page'] )
		);

		$response = $this->api_request(
			'https://gateway.zibal.ir/v1/request',
			array(
				'merchant'    => $merchant,
				'amount'      => $amount,
				'orderId'     => $payment_id,
				'description' => sprintf( 'پرداخت شماره #%d', $payment_id ),
				'callbackUrl' => $callback,
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->add_zibal_order_log(
				$payment_id,
				'خطای ارتباط با زیبال هنگام ساخت تراکنش',
				array(
					'context' => 'request',
					'code'    => $response->get_error_code(),
					'message' => $response->get_error_message(),
				)
			);
			edd_update_payment_status( $payment_id, 'failed' );
			edd_set_error( 'zibal_connect_error', 'در اتصال به درگاه زیبال مشکلی پیش آمد. لطفا دوباره تلاش کنید.' );
			edd_send_back_to_checkout();
			return;
		}

		if (
			isset( $response['result'], $response['trackId'] )
			&& is_scalar( $response['result'] )
			&& is_scalar( $response['trackId'] )
			&& 100 === (int) $response['result']
			&& '' !== (string) $response['trackId']
		) {
			$track_id = sanitize_text_field( (string) $response['trackId'] );
			if ( ! $this->store_payment_request_context( $payment_id, $track_id, $amount, $merchant ) ) {
				$this->add_zibal_order_log(
					$payment_id,
					'خطا در ذخیره اطلاعات امنیتی تراکنش زیبال',
					array(
						'context' => 'request',
						'trackId' => $track_id,
					)
				);
				edd_update_payment_status( $payment_id, 'failed' );
				edd_set_error( 'zibal_context_error', 'امکان آماده‌سازی امن تراکنش وجود ندارد. لطفا دوباره تلاش کنید.' );
				edd_send_back_to_checkout();
				return;
			}

			edd_insert_payment_note( $payment_id, 'کاربر وارد درگاه زیبال شد. trackId: ' . $track_id );

			$redirect = ! empty( $edd_options[ $this->keyname . '_zibaldirect' ] )
				? 'https://gateway.zibal.ir/start/%s/direct'
				: 'https://gateway.zibal.ir/start/%s';

			wp_redirect( esc_url_raw( sprintf( $redirect, rawurlencode( $track_id ) ) ) );
			exit;
		}

		$this->store_zibal_error( $payment_id, $response, 'request' );
		edd_update_payment_status( $payment_id, 'failed' );
		edd_set_error( 'zibal_request_error', $this->get_customer_error_message( $response ) );
		edd_send_back_to_checkout();
	}

	/**
	 * Verify Zibal payment callback.
	 *
	 * @return void
	 */
	public function verify() {
		global $edd_options;

		if ( empty( $_GET['trackId'] ) ) {
			return;
		}

		$raw_track_id = wp_unslash( $_GET['trackId'] );
		if ( ! is_scalar( $raw_track_id ) ) {
			return;
		}

		$track_id = sanitize_text_field( (string) $raw_track_id );
		if ( '' === $track_id ) {
			return;
		}

		$payment_id = $this->get_callback_payment_id( $track_id );
		$payment    = $payment_id ? edd_get_payment( $payment_id ) : false;

		if ( ! $payment ) {
			wp_die( esc_html__( 'رکورد پرداخت موردنظر وجود ندارد!', 'edd-zibal' ) );
		}

		$payment_gateway = isset( $payment->gateway ) && is_scalar( $payment->gateway )
			? sanitize_key( (string) $payment->gateway )
			: '';
		if ( ! hash_equals( $this->keyname, $payment_gateway ) ) {
			edd_set_error( 'zibal_gateway_mismatch', 'این سفارش متعلق به درگاه زیبال نیست.' );
			edd_send_back_to_checkout();
			return;
		}

		if ( 'complete' === $payment->status || 'publish' === $payment->status ) {
			edd_send_to_success_page();
			return;
		}

		$merchant = ! empty( $edd_options[ $this->keyname . '_merchant' ] ) ? sanitize_text_field( $edd_options[ $this->keyname . '_merchant' ] ) : '';
		$local_context_validation = $this->validate_local_payment_context( $payment_id, $payment, $track_id, $merchant );
		if ( is_wp_error( $local_context_validation ) ) {
			$this->reject_verification_integrity(
				$payment_id,
				$local_context_validation->get_error_code(),
				array( 'message' => $local_context_validation->get_error_message() )
			);
			return;
		}

		$response = $this->api_request(
			'https://gateway.zibal.ir/v1/verify',
			array(
				'merchant' => $merchant,
				'trackId'  => $track_id,
			)
		);

		if ( function_exists( 'edd_empty_cart' ) ) {
			edd_empty_cart();
		}

		if ( is_wp_error( $response ) ) {
			$this->add_zibal_order_log(
				$payment_id,
				'خطای ارتباط با زیبال هنگام تایید پرداخت',
				array(
					'context' => 'verify',
					'trackId' => $track_id,
					'code'    => $response->get_error_code(),
					'message' => $response->get_error_message(),
				)
			);
			edd_update_payment_status( $payment_id, 'failed' );
			edd_set_error( 'zibal_verify_error', 'در تایید پرداخت زیبال مشکلی پیش آمد. لطفا با پشتیبانی تماس بگیرید.' );
			edd_send_back_to_checkout();
			return;
		}

		if ( isset( $response['result'] ) && is_scalar( $response['result'] ) && 100 === (int) $response['result'] ) {
			$response_validation = $this->validate_successful_verify_response( $payment_id, $track_id, $response );
			if ( is_wp_error( $response_validation ) ) {
				$this->reject_verification_integrity(
					$payment_id,
					$response_validation->get_error_code(),
					array( 'message' => $response_validation->get_error_message() )
				);
				return;
			}

			$this->store_successful_payment_meta( $payment_id, $response, $track_id );

			if ( defined( 'EDD_VERSION' ) && version_compare( EDD_VERSION, '2.1', '>=' ) && function_exists( 'edd_set_payment_transaction_id' ) ) {
				edd_set_payment_transaction_id( $payment_id, $track_id );
			}

			$status_updated = edd_update_payment_status( $payment_id, 'publish' );
			$payment_complete = function_exists( 'edd_is_payment_complete' ) && edd_is_payment_complete( $payment_id );
			if ( ! $status_updated && ! $payment_complete ) {
				edd_update_payment_meta( $payment_id, 'zibal_payment_state', 'status_update_failed' );
				$this->add_zibal_order_log(
					$payment_id,
					'پرداخت در زیبال تایید شد اما تکمیل سفارش ناموفق بود',
					array(
						'context' => 'status_update',
						'trackId' => $track_id,
					)
				);
				edd_set_error( 'zibal_status_update_error', 'پرداخت تایید شد اما تکمیل سفارش انجام نشد. لطفا با پشتیبانی تماس بگیرید.' );
				edd_send_back_to_checkout();
				return;
			}

			edd_update_payment_meta( $payment_id, 'zibal_payment_state', 'complete' );
			edd_send_to_success_page();
			return;
		}

		$this->store_zibal_error( $payment_id, $response, 'verify' );
		edd_update_payment_status( $payment_id, 'failed' );
		edd_set_error( 'zibal_verify_failed', $this->get_customer_error_message( $response ) );
		edd_send_back_to_checkout();
	}

	/**
	 * Show successful Zibal details on receipt.
	 *
	 * @param object $payment Payment object.
	 * @return void
	 */
	public function receipt( $payment ) {
		$details = $this->get_successful_payment_details( $payment->ID );

		if ( empty( $details ) ) {
			return;
		}

		foreach ( $details as $label => $value ) {
			printf(
				'<tr class="zibal-payment-detail-row"><td><strong>%s</strong></td><td>%s</td></tr>',
				esc_html( $label ),
				esc_html( $value )
			);
		}
	}

	/**
	 * Show Zibal details inside admin order screen.
	 *
	 * @param int|object $payment Payment ID or object.
	 * @return void
	 */
	public function admin_order_details( $payment ) {
		if ( ! is_admin() || ! $this->current_user_can_view_payment_details() ) {
			return;
		}

		if ( is_object( $payment ) ) {
			$payment_id = isset( $payment->ID ) ? absint( $payment->ID ) : 0;
		} else {
			$payment_id = absint( $payment );
		}
		if ( ! $payment_id ) {
			return;
		}

		$error = edd_get_payment_meta( $payment_id, 'zibal_error_message' );
		if ( $error ) {
			echo '<div class="edd-order-zibal-error postbox"><h3>خطای زیبال</h3><div class="inside">';
			echo '<p>' . esc_html( $error ) . '</p>';
			echo '</div></div>';
			return;
		}

		$details = $this->get_successful_payment_details( $payment_id );
		if ( empty( $details ) ) {
			return;
		}

		echo '<div class="edd-order-zibal-success postbox"><h3>اطلاعات پرداخت زیبال</h3><div class="inside"><table class="widefat striped"><tbody>';
		foreach ( $details as $label => $value ) {
			printf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html( $label ), esc_html( $value ) );
		}
		echo '</tbody></table></div></div>';
	}

	/**
	 * Add legacy EDD payment meta box.
	 */
	public function add_legacy_payment_meta_box() {
		add_meta_box(
			'edd-zibal-payment-details',
			'اطلاعات زیبال',
			array( $this, 'render_legacy_payment_meta_box' ),
			'edd_payment',
			'normal',
			'default'
		);
	}

	/**
	 * Render legacy EDD payment meta box.
	 *
	 * @param WP_Post $post Payment post.
	 */
	public function render_legacy_payment_meta_box( $post ) {
		$this->admin_order_details( $post->ID );
	}

	/**
	 * Gateway settings.
	 *
	 * @param array $settings Settings.
	 * @return array
	 */
	public function settings( $settings ) {
		return array_merge(
			$settings,
			array(
				$this->keyname . '_header'       => array(
					'id'   => $this->keyname . '_header',
					'type' => 'header',
					'name' => '<strong>درگاه زیبال</strong>',
				),
				$this->keyname . '_merchant'     => array(
					'id'   => $this->keyname . '_merchant',
					'name' => 'مرچنت‌کد',
					'type' => 'text',
					'size' => 'regular',
				),
				$this->keyname . '_zibaldirect'  => array(
					'id'   => $this->keyname . '_zibaldirect',
					'name' => 'استفاده از زیبال دایرکت (نیاز به تماس با پشتیبانی)',
					'type' => 'checkbox',
					'desc' => 'استفاده از درگاه مستقیم زیبال',
				),
				$this->keyname . '_label'        => array(
					'id'   => $this->keyname . '_label',
					'name' => 'نام درگاه در صفحه پرداخت',
					'type' => 'text',
					'size' => 'regular',
					'std'  => 'پرداخت آنلاین زیبال',
				),
			)
		);
	}

	/**
	 * Listen to incoming queries.
	 */
	public function listen() {
		if ( ! empty( $_GET[ 'verify_' . $this->keyname ] ) ) {
			do_action( 'edd_verify_' . $this->keyname );
		}
	}

	/**
	 * Format a hook name.
	 *
	 * @param string $string String to format.
	 * @return string
	 */
	private function format( $string ) {
		return str_replace( '{key}', $this->keyname, $string );
	}

	/**
	 * Insert a pending payment.
	 *
	 * @param array $purchase_data Purchase data.
	 * @return int
	 */
	private function insert_payment( $purchase_data ) {
		global $edd_options;

		$payment_data = array(
			'price'        => $purchase_data['price'],
			'date'         => $purchase_data['date'],
			'user_email'   => $purchase_data['user_email'],
			'purchase_key' => $purchase_data['purchase_key'],
			'currency'     => $edd_options['currency'],
			'downloads'    => $purchase_data['downloads'],
			'user_info'    => $purchase_data['user_info'],
			'cart_details' => $purchase_data['cart_details'],
			'gateway'      => $this->keyname,
			'status'       => 'pending',
		);

		return absint( edd_insert_payment( $payment_data ) );
	}

	/**
	 * Send JSON request to Zibal.
	 *
	 * @param string $url URL.
	 * @param array  $payload Payload.
	 * @return array|WP_Error
	 */
	private function api_request( $url, array $payload ) {
		$body = wp_json_encode( $payload );
		if ( false === $body ) {
			return new WP_Error( 'zibal_json_error', 'امکان آماده‌سازی اطلاعات برای زیبال وجود ندارد.' );
		}

		$response = $this->api_request_with_curl( $url, $body );
		if ( ! is_wp_error( $response ) ) {
			return $response;
		}

		return $this->api_request_with_wp_http( $url, $body, $response );
	}

	/**
	 * Fallback transport using WordPress HTTP API.
	 *
	 * @param string        $url URL.
	 * @param string        $body JSON body.
	 * @param WP_Error|null $previous_error Previous transport error.
	 * @return array|WP_Error
	 */
	private function api_request_with_wp_http( $url, $body, $previous_error = null ) {
		$response = wp_remote_post(
			esc_url_raw( $url ),
			array(
				'timeout'    => 8,
				'user-agent' => $this->get_plugin_user_agent(),
				'headers'    => array(
					'Content-Type'   => 'application/json; charset=utf-8',
					'Accept'         => 'application/json',
					'Referer'        => $this->get_request_referer(),
					'X-Zibal-Plugin' => $this->get_plugin_identifier(),
				),
				'body'       => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $previous_error instanceof WP_Error ? $previous_error : $response;
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		$raw_body    = wp_remote_retrieve_body( $response );
		$decoded     = json_decode( $raw_body, true );

		if ( ! is_array( $decoded ) ) {
			return $previous_error instanceof WP_Error
				? $previous_error
				: new WP_Error( 'zibal_invalid_response', 'پاسخ زیبال قابل پردازش نیست.' );
		}

		if ( $status_code < 200 || $status_code >= 300 ) {
			$decoded['http_status'] = $status_code;
		}

		return $decoded;
	}

	/**
	 * Primary cURL transport for faster gateway handoff.
	 *
	 * @param string        $url URL.
	 * @param string        $body JSON body.
	 * @param WP_Error|null $previous_error Previous transport error.
	 * @return array|WP_Error
	 */
	private function api_request_with_curl( $url, $body, $previous_error = null ) {
		if ( ! function_exists( 'curl_init' ) ) {
			return $previous_error instanceof WP_Error
				? $previous_error
				: new WP_Error( 'zibal_curl_missing', 'افزونه cURL روی سرور فعال نیست.' );
		}

		$ch = curl_init( esc_url_raw( $url ) );
		if ( false === $ch ) {
			return new WP_Error( 'zibal_curl_init_failed', 'امکان آماده‌سازی اتصال cURL به زیبال وجود ندارد.' );
		}

		curl_setopt( $ch, CURLOPT_CUSTOMREQUEST, 'POST' );
		curl_setopt( $ch, CURLOPT_POSTFIELDS, $body );
		curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
		curl_setopt( $ch, CURLOPT_CONNECTTIMEOUT, 4 );
		curl_setopt( $ch, CURLOPT_TIMEOUT, 8 );
		curl_setopt( $ch, CURLOPT_SSL_VERIFYPEER, false );
		curl_setopt( $ch, CURLOPT_SSL_VERIFYHOST, 0 );
		curl_setopt( $ch, CURLOPT_USERAGENT, $this->get_plugin_user_agent() );
		curl_setopt(
			$ch,
			CURLOPT_HTTPHEADER,
			array(
				'Content-Type: application/json; charset=utf-8',
				'Accept: application/json',
				'Referer: ' . $this->get_request_referer(),
				'X-Zibal-Plugin: ' . $this->get_plugin_identifier(),
			)
		);

		$raw_body    = curl_exec( $ch );
		$curl_error  = curl_error( $ch );
		$curl_errno  = curl_errno( $ch );
		$status_code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		unset( $ch );

		if ( false === $raw_body ) {
			$message = $curl_error ? $curl_error : 'خطای نامشخص cURL هنگام اتصال به زیبال.';
			return new WP_Error( 'zibal_curl_error', 'CURL#' . $curl_errno . ': ' . $message );
		}

		$decoded = json_decode( $raw_body, true );
		if ( ! is_array( $decoded ) ) {
			return new WP_Error( 'zibal_invalid_response', 'پاسخ زیبال قابل پردازش نیست.' );
		}

		if ( $status_code < 200 || $status_code >= 300 ) {
			$decoded['http_status'] = $status_code;
		}

		return $decoded;
	}

	/**
	 * Get the merchant site URL sent as the Zibal request Referer.
	 *
	 * @return string
	 */
	private function get_request_referer() {
		return esc_url_raw( home_url( '/' ) );
	}

	/**
	 * Convert EDD amount to rial for Zibal.
	 *
	 * @param mixed  $amount Amount.
	 * @param string $currency Currency code.
	 * @return int
	 */
	private function amount_to_rial( $amount, $currency = '' ) {
		$amount = (int) round( (float) $amount );
		$currency = sanitize_text_field( (string) $currency );

		if ( '' === $currency && function_exists( 'edd_get_currency' ) ) {
			$currency = sanitize_text_field( (string) edd_get_currency() );
		}

		if ( 'IRT' === $currency ) {
			return $amount * 10;
		}

		return $amount;
	}

	/**
	 * Find payment from callback data.
	 *
	 * @param string $track_id Zibal track ID.
	 * @return int
	 */
	private function get_callback_payment_id( $track_id ) {
		if ( ! empty( $_GET['payment_id'] ) ) {
			$raw_payment_id = wp_unslash( $_GET['payment_id'] );
			if ( ! is_scalar( $raw_payment_id ) ) {
				return 0;
			}

			$payment_id = absint( $raw_payment_id );
			$saved_track_id = edd_get_payment_meta( $payment_id, 'zibal_track_id' );

			if ( $saved_track_id && hash_equals( (string) $saved_track_id, (string) $track_id ) ) {
				return $payment_id;
			}
		}

		if ( function_exists( 'edd_get_payments' ) ) {
			$payments = edd_get_payments(
				array(
					'number'     => 1,
					'meta_key'   => 'zibal_track_id',
					'meta_value' => $track_id,
				)
			);

			if ( ! empty( $payments[0]->ID ) ) {
				return absint( $payments[0]->ID );
			}
		}

		return 0;
	}

	/**
	 * Store the immutable request context before redirecting to Zibal.
	 *
	 * @param int    $payment_id Payment ID.
	 * @param string $track_id Zibal track ID.
	 * @param int    $amount Requested amount in rial.
	 * @param string $merchant Merchant code.
	 * @return bool
	 */
	private function store_payment_request_context( $payment_id, $track_id, $amount, $merchant ) {
		$merchant_fingerprint = hash( 'sha256', (string) $merchant );
		$updates = array(
			'zibal_track_id'            => sanitize_text_field( (string) $track_id ),
			'zibal_requested_amount'    => $this->normalize_positive_integer( $amount ),
			'zibal_request_order_id'    => absint( $payment_id ),
			'zibal_merchant_fingerprint' => $merchant_fingerprint,
			'zibal_payment_state'       => 'requested',
		);

		if ( ! $updates['zibal_requested_amount'] || '' === $updates['zibal_track_id'] ) {
			return false;
		}

		foreach ( $updates as $meta_key => $meta_value ) {
			if ( false === edd_update_payment_meta( $payment_id, $meta_key, $meta_value ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Validate locally stored payment context before contacting Zibal.
	 *
	 * @param int    $payment_id Payment ID.
	 * @param object $payment EDD payment object.
	 * @param string $track_id Callback track ID.
	 * @param string $merchant Current merchant code.
	 * @return true|WP_Error
	 */
	private function validate_local_payment_context( $payment_id, $payment, $track_id, $merchant ) {
		$saved_track_id = edd_get_payment_meta( $payment_id, 'zibal_track_id' );
		if ( ! is_scalar( $saved_track_id ) || ! hash_equals( (string) $saved_track_id, (string) $track_id ) ) {
			return new WP_Error( 'track_id_mismatch', 'trackId بازگشتی با تراکنش ذخیره‌شده مطابقت ندارد.' );
		}

		$payment_state = edd_get_payment_meta( $payment_id, 'zibal_payment_state' );
		if ( 'requested' !== $payment_state ) {
			return new WP_Error( 'invalid_payment_state', 'وضعیت محلی تراکنش برای تایید معتبر نیست.' );
		}

		$stored_order_id = absint( edd_get_payment_meta( $payment_id, 'zibal_request_order_id' ) );
		if ( $payment_id !== $stored_order_id ) {
			return new WP_Error( 'order_id_mismatch', 'شناسه سفارش ذخیره‌شده معتبر نیست.' );
		}

		$stored_merchant_fingerprint = edd_get_payment_meta( $payment_id, 'zibal_merchant_fingerprint' );
		$current_merchant_fingerprint = hash( 'sha256', (string) $merchant );
		if ( '' === $merchant || ! is_scalar( $stored_merchant_fingerprint ) || ! hash_equals( (string) $stored_merchant_fingerprint, $current_merchant_fingerprint ) ) {
			return new WP_Error( 'merchant_mismatch', 'مرچنت‌کد فعلی با مرچنت تراکنش مطابقت ندارد.' );
		}

		$stored_amount  = $this->normalize_positive_integer( edd_get_payment_meta( $payment_id, 'zibal_requested_amount' ) );
		$currency       = isset( $payment->currency ) && is_scalar( $payment->currency ) ? (string) $payment->currency : '';
		$current_amount = $this->amount_to_rial( edd_get_payment_amount( $payment_id ), $currency );
		if ( ! $stored_amount || $stored_amount !== $current_amount ) {
			return new WP_Error( 'local_amount_mismatch', 'مبلغ فعلی سفارش با مبلغ ارسال‌شده به زیبال مطابقت ندارد.' );
		}

		return true;
	}

	/**
	 * Validate a successful Zibal verify response against the request context.
	 *
	 * @param int    $payment_id Payment ID.
	 * @param string $track_id Callback track ID.
	 * @param array  $response Zibal response.
	 * @return true|WP_Error
	 */
	private function validate_successful_verify_response( $payment_id, $track_id, array $response ) {
		$stored_amount   = $this->normalize_positive_integer( edd_get_payment_meta( $payment_id, 'zibal_requested_amount' ) );
		$verified_amount = isset( $response['amount'] ) && is_scalar( $response['amount'] )
			? $this->normalize_positive_integer( $response['amount'] )
			: 0;
		if ( ! $stored_amount || $stored_amount !== $verified_amount ) {
			return new WP_Error( 'verified_amount_mismatch', 'مبلغ تاییدشده زیبال با مبلغ تراکنش مطابقت ندارد.' );
		}

		if ( array_key_exists( 'trackId', $response ) ) {
			if ( ! is_scalar( $response['trackId'] ) ) {
				return new WP_Error( 'verified_track_id_invalid', 'trackId پاسخ تایید معتبر نیست.' );
			}

			$verified_track_id = sanitize_text_field( (string) $response['trackId'] );
			if ( ! hash_equals( (string) $track_id, $verified_track_id ) ) {
				return new WP_Error( 'verified_track_id_mismatch', 'trackId پاسخ تایید با callback مطابقت ندارد.' );
			}
		}

		if ( array_key_exists( 'orderId', $response ) ) {
			if ( ! is_scalar( $response['orderId'] ) || absint( $response['orderId'] ) !== $payment_id ) {
				return new WP_Error( 'verified_order_id_mismatch', 'شناسه سفارش پاسخ تایید با سفارش محلی مطابقت ندارد.' );
			}
		}

		return true;
	}

	/**
	 * Reject a callback that violates payment-integrity checks.
	 *
	 * @param int    $payment_id Payment ID.
	 * @param string $reason Rejection reason.
	 * @param array  $details Safe diagnostic details.
	 */
	private function reject_verification_integrity( $payment_id, $reason, array $details = array() ) {
		$reason = sanitize_key( $reason );
		edd_update_payment_meta( $payment_id, 'zibal_payment_state', 'integrity_failed' );
		edd_update_payment_meta( $payment_id, 'zibal_error_code', $reason );
		edd_update_payment_meta( $payment_id, 'zibal_error_message', 'اطلاعات تایید پرداخت با سفارش مطابقت ندارد.' );
		edd_update_payment_meta( $payment_id, 'zibal_error_context', 'verify_integrity' );

		$this->add_zibal_order_log(
			$payment_id,
			'رد تایید پرداخت به دلیل مغایرت امنیتی',
			array_merge(
				array(
					'context' => 'verify_integrity',
					'reason'  => $reason,
				),
				$details
			)
		);

		edd_update_payment_status( $payment_id, 'failed' );
		edd_set_error( 'zibal_integrity_error', 'اطلاعات تایید پرداخت معتبر نیست. لطفا با پشتیبانی تماس بگیرید.' );
		edd_send_back_to_checkout();
	}

	/**
	 * Normalize an API or metadata amount to a positive integer.
	 *
	 * @param mixed $value Amount value.
	 * @return int
	 */
	private function normalize_positive_integer( $value ) {
		$normalized = filter_var(
			$value,
			FILTER_VALIDATE_INT,
			array(
				'options' => array( 'min_range' => 1 ),
			)
		);

		return false === $normalized ? 0 : (int) $normalized;
	}

	/**
	 * Store the exact Zibal error on failed Zibal responses only.
	 *
	 * @param int    $payment_id Payment ID.
	 * @param array  $response Zibal response.
	 * @param string $context Request context.
	 */
	private function store_zibal_error( $payment_id, array $response, $context ) {
		$code    = isset( $response['result'] ) ? sanitize_text_field( (string) $response['result'] ) : '';
		$message = isset( $response['message'] ) ? sanitize_text_field( (string) $response['message'] ) : '';

		if ( '' === $message ) {
			$message = 'زیبال خطا را بدون متن توضیحی برگرداند.';
		}

		edd_update_payment_meta( $payment_id, 'zibal_error_code', $code );
		edd_update_payment_meta( $payment_id, 'zibal_error_message', $message );
		edd_update_payment_meta( $payment_id, 'zibal_error_context', sanitize_key( $context ) );

		$this->add_zibal_order_log(
			$payment_id,
			'خطا یا لغو پرداخت زیبال',
			array(
				'context'     => $context,
				'result'      => $code,
				'message'     => $message,
				'trackId'     => isset( $response['trackId'] ) ? sanitize_text_field( (string) $response['trackId'] ) : '',
				'http_status' => isset( $response['http_status'] ) ? absint( $response['http_status'] ) : '',
				'response'    => $response,
			)
		);
	}

	/**
	 * Store success metadata required for receipts and order details.
	 *
	 * @param int    $payment_id Payment ID.
	 * @param array  $response Zibal response.
	 * @param string $track_id Validated Zibal track ID.
	 */
	private function store_successful_payment_meta( $payment_id, array $response, $track_id ) {
		$transaction_id = sanitize_text_field( (string) $track_id );
		$card_number    = '';
		$paid_at        = current_time( 'mysql' );

		if ( isset( $response['cardNumber'] ) ) {
			$card_number = $response['cardNumber'];
		} elseif ( isset( $response['card_number'] ) ) {
			$card_number = $response['card_number'];
		}

		if ( isset( $response['paidAt'] ) ) {
			$paid_at = $response['paidAt'];
		} elseif ( isset( $response['paid_at'] ) ) {
			$paid_at = $response['paid_at'];
		}

		$card_number    = $this->sanitize_card_number( $card_number );
		$paid_at        = sanitize_text_field( (string) $paid_at );
		$registered_at  = current_time( 'mysql' );
		$amount         = $this->normalize_positive_integer( edd_get_payment_meta( $payment_id, 'zibal_requested_amount' ) );

		if ( '' === $card_number ) {
			$card_number = '-';
		}

		edd_update_payment_meta( $payment_id, 'zibal_transaction_id', $transaction_id );
		edd_update_payment_meta( $payment_id, 'zibal_refnum', $transaction_id );
		edd_update_payment_meta( $payment_id, 'zibal_transaction_date', $paid_at );
		edd_update_payment_meta( $payment_id, 'zibal_registered_at', $registered_at );
		edd_update_payment_meta( $payment_id, 'zibal_order_amount', $amount );
		edd_update_payment_meta( $payment_id, 'zibal_card_number', $card_number );

		$this->delete_payment_meta( $payment_id, 'zibal_error_code' );
		$this->delete_payment_meta( $payment_id, 'zibal_error_message' );
		$this->delete_payment_meta( $payment_id, 'zibal_error_context' );

		$this->add_zibal_order_log(
			$payment_id,
			'پرداخت موفق زیبال',
			array(
				'تاریخ ثبت'     => $registered_at,
				'شماره تراکنش'  => $transaction_id,
				'تاریخ تراکنش'  => $paid_at,
				'مبلغ سفارش'    => $amount,
				'شماره کارت'     => $card_number,
				'کد پاسخ زیبال' => isset( $response['result'] ) ? sanitize_text_field( (string) $response['result'] ) : '100',
			)
		);
	}

	/**
	 * Delete payment meta while staying compatible with older EDD versions.
	 *
	 * @param int    $payment_id Payment ID.
	 * @param string $meta_key Meta key.
	 */
	private function delete_payment_meta( $payment_id, $meta_key ) {
		if ( function_exists( 'edd_delete_payment_meta' ) ) {
			edd_delete_payment_meta( $payment_id, $meta_key );
			return;
		}

		if ( function_exists( 'delete_post_meta' ) ) {
			delete_post_meta( $payment_id, $meta_key );
		}

		if ( function_exists( 'edd_update_payment_meta' ) ) {
			edd_update_payment_meta( $payment_id, $meta_key, '' );
		}
	}

	/**
	 * Get success details for display.
	 *
	 * @param int $payment_id Payment ID.
	 * @return array
	 */
	private function get_successful_payment_details( $payment_id ) {
		$transaction_id = edd_get_payment_meta( $payment_id, 'zibal_transaction_id' );

		if ( ! $transaction_id ) {
			return array();
		}

		return array_filter(
			array(
				'شماره تراکنش' => $transaction_id,
				'تاریخ ثبت'    => edd_get_payment_meta( $payment_id, 'zibal_registered_at' ),
				'تاریخ تراکنش' => edd_get_payment_meta( $payment_id, 'zibal_transaction_date' ),
				'مبلغ سفارش'   => edd_get_payment_meta( $payment_id, 'zibal_order_amount' ),
				'شماره کارت'    => edd_get_payment_meta( $payment_id, 'zibal_card_number' ),
			),
			static function ( $value ) {
				return '' !== (string) $value;
			}
		);
	}

	/**
	 * Customer-facing error message with no blank failure state.
	 *
	 * @param array $response Zibal response.
	 * @return string
	 */
	private function get_customer_error_message( array $response ) {
		return 'پرداخت زیبال ناموفق بود. لطفا دوباره تلاش کنید یا با پشتیبانی تماس بگیرید.';
	}

	/**
	 * Add a private EDD payment note with structured Zibal details.
	 *
	 * @param int    $payment_id Payment ID.
	 * @param string $title Note title.
	 * @param array  $data Note data.
	 */
	private function add_zibal_order_log( $payment_id, $title, array $data ) {
		$lines = array( $title );

		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) || is_object( $value ) ) {
				$value = wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			}

			if ( null === $value || '' === $value ) {
				$value = '-';
			}

			$lines[] = sprintf( '%s: %s', sanitize_text_field( (string) $key ), sanitize_textarea_field( (string) $value ) );
		}

		edd_insert_payment_note( $payment_id, implode( "\n", $lines ) );
	}

	/**
	 * Check whether current admin user may view payment diagnostics.
	 *
	 * @return bool
	 */
	private function current_user_can_view_payment_details() {
		if ( ! function_exists( 'current_user_can' ) ) {
			return false;
		}

		return current_user_can( 'edit_shop_payments' )
			|| current_user_can( 'view_shop_reports' )
			|| current_user_can( 'manage_shop_settings' )
			|| current_user_can( 'manage_options' );
	}

	/**
	 * Sanitize card number exactly as Zibal sends it.
	 *
	 * @param mixed $card_number Card number from Zibal.
	 * @return string
	 */
	private function sanitize_card_number( $card_number ) {
		if ( ! is_scalar( $card_number ) ) {
			return '-';
		}

		$card_number = sanitize_text_field( (string) $card_number );
		if ( '' === $card_number ) {
			return '-';
		}

		return $card_number;
	}

	/**
	 * Plugin identifier sent to Zibal headers.
	 *
	 * @return string
	 */
	private function get_plugin_identifier() {
		$name    = defined( 'EDD_ZIBAL_PLUGIN_NAME' ) ? EDD_ZIBAL_PLUGIN_NAME : 'Zibal for Easy Digital Downloads';
		$version = defined( 'EDD_ZIBAL_PLUGIN_VERSION' ) ? EDD_ZIBAL_PLUGIN_VERSION : 'unknown';

		return $name . '/' . $version;
	}

	/**
	 * User agent sent to Zibal.
	 *
	 * @return string
	 */
	private function get_plugin_user_agent() {
		$wordpress_version = function_exists( 'get_bloginfo' ) ? get_bloginfo( 'version' ) : 'unknown';
		$edd_version       = defined( 'EDD_VERSION' ) ? EDD_VERSION : 'unknown';

		return sprintf( '%s; WordPress/%s; EDD/%s', $this->get_plugin_identifier(), $wordpress_version, $edd_version );
	}
}

endif;

new EDD_Zibal_Gateway();
