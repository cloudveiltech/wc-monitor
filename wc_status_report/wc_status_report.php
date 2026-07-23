<?php
/*
  Plugin Name: WooCommerce Check Webhooks Status Report
  Plugin URI:
  Description: This plugin generate a mail report of bad status or deactivated WooCommerce Webhooks.
  Version: 1.0.1
  Author: CloudVeil Technology
  Author URI:

  Copyright: CloudVeil Technology
  License: GPLv2 or later
  License URI: URI: https://www.gnu.org/licenses/gpl-2.0.html

  Developers:
 */

defined('ABSPATH') or exit;

register_activation_hook(__FILE__, 'cv_status_activation');
register_deactivation_hook(__FILE__, 'cv_status_deactivation');

/**
 * Plugin activation: seed webhook snapshot and schedule monitoring.
 */
function cv_status_activation() {
	$plugin = CV_Check_Status::get_instance();
	update_option('cs_webhooks_statuses', $plugin->get_webhooks());
	delete_option('cv_status_wc_disabled_notified');

	if (!wp_next_scheduled('cv_status_check_webhooks')) {
		wp_schedule_event(time(), 'hourly', 'cv_status_check_webhooks');
	}
}

/**
 * Plugin deactivation: clear scheduled checks and stored emails.
 */
function cv_status_deactivation() {
	$timestamp = wp_next_scheduled('cv_status_check_webhooks');
	if ($timestamp) {
		wp_unschedule_event($timestamp, 'cv_status_check_webhooks');
	}
	wp_clear_scheduled_hook('cv_status_check_webhooks');

	delete_option('cv_status_emails');
	delete_option('cv_status_wc_disabled_notified');
}

class CV_Check_Status {

	private static $instance = null;
	private $options;
	private $dir;
	private $url;
	private $menu_hook;

	public static function get_instance() {
		if (is_null(self::$instance)) {
			self::$instance = new self;
		}
		return self::$instance;
	}

	function __construct() {
		$stored = get_option('cv_status_emails', array());
		$this->options = is_array($stored) ? $stored : array();
		$this->dir = plugin_dir_path(__FILE__);
		$this->url = plugin_dir_url(__FILE__);
		$this->init();
	}

	private function init() {
		add_action('cv_status_check_webhooks', array($this, 'check_for_webhooks'));
		add_action('admin_init', array($this, 'maybe_schedule_cron'));

		if (is_admin()) {
			add_action('admin_menu', array($this, 'adm_menu'));
			add_action('admin_enqueue_scripts', array($this, 'enqueue'));

			add_action('wp_ajax_cv_delete_item', array($this, 'delete_item'));
			add_action('wp_ajax_cv_save_item', array($this, 'update_item'));
			add_action('wp_ajax_cv_add_item', array($this, 'add_item'));
		}
	}

	/**
	 * Schedule hourly monitoring if missing (e.g. upgrade without reactivation).
	 */
	public function maybe_schedule_cron() {
		if (!wp_next_scheduled('cv_status_check_webhooks')) {
			wp_schedule_event(time(), 'hourly', 'cv_status_check_webhooks');
		}
	}

	/**
	 * Ensure capability + nonce for AJAX mutations.
	 */
	private function authorize_ajax() {
		if (!current_user_can('manage_options')) {
			wp_send_json_error(array('message' => 'Forbidden'), 403);
		}

		check_ajax_referer('cv_status_ajax', 'nonce');
	}

	/**
	 * Normalize and validate an email from request input.
	 *
	 * @param string $email Raw email value.
	 * @return string|false Sanitized email or false if invalid.
	 */
	private function sanitize_notification_email($email) {
		$email = sanitize_email(wp_unslash($email));
		if (empty($email) || !is_email($email)) {
			return false;
		}
		return $email;
	}

	public function get_webhooks() {
		if (!class_exists('WooCommerce') && !post_type_exists('shop_webhook')) {
			return array();
		}

		$args = array(
			'post_type' => 'shop_webhook',
			'posts_per_page' => -1,
			'post_status' => array('publish', 'draft', 'pending'),
			'fields' => 'ids',
			'no_found_rows' => true,
		);

		$query = new WP_Query($args);
		$webhooks_array = array();

		foreach ($query->posts as $post_id) {
			$status = get_post_status($post_id);
			switch ($status) {
				case 'publish':
					$mapped = 'active';
					break;
				case 'pending':
					$mapped = 'disabled';
					break;
				case 'draft':
				default:
					$mapped = 'paused';
					break;
			}
			$webhooks_array[(int) $post_id] = $mapped;
		}

		return $webhooks_array;
	}

	public function enqueue($hook) {
		if ($hook !== $this->menu_hook) {
			return;
		}

		wp_enqueue_style('cv_status_css', $this->url . 'assets/css/cv_status.css', array(), '1.0.1');
		wp_enqueue_script('cv_status_js', $this->url . 'assets/js/cv_status.js', array('jquery'), '1.0.1', true);
		wp_localize_script('cv_status_js', 'cv_status', array(
			'ajax_url' => admin_url('admin-ajax.php'),
			'nonce' => wp_create_nonce('cv_status_ajax'),
		));
	}

	public function adm_menu() {
		$this->menu_hook = add_menu_page(
			'CloudVeil WC Status',
			'CloudVeil WC Status',
			'manage_options',
			'cv_wc_status',
			array($this, 'setting_page')
		);
	}

	public function setting_page() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('You do not have permission to access this page.', 'wc-monitor'));
		}

		$this->check_for_webhooks();
		?>
		<div class="wrap">
			<h2><?php echo esc_html__('CloudVeil WooCommerce Status', 'wc-monitor'); ?></h2>

			<h4><?php echo esc_html__('Enabled E-mail for send status letter', 'wc-monitor'); ?></h4>
			<div class="email_array">
				<?php $this->render_email_rows(); ?>
			</div>

			<h4><?php echo esc_html__('Add new E-mail for send status', 'wc-monitor'); ?></h4>

			<form method="post">
				<div class="cv_add_email">
					<input type="text" class="button" value="" name="cv_email_add" placeholder="<?php echo esc_attr__('E-mail', 'wc-monitor'); ?>" />
					<input type="submit" class="button button-primary button-cv_add_new" value="<?php echo esc_attr__('Add New +', 'wc-monitor'); ?>" name="add_emails" />
				</div>
			</form>
		</div>
		<?php
	}

	/**
	 * Render stored notification email rows (escaped).
	 */
	private function render_email_rows() {
		foreach ($this->options as $key => $row) {
			$key = (int) $key;
			$email = esc_attr($row);
			?>
			<div class="cv_set_email cv_set_email-<?php echo esc_attr((string) $key); ?>" data-key="<?php echo esc_attr((string) $key); ?>">
				<input type="text" class="button" value="<?php echo $email; ?>" name="cv_email_<?php echo esc_attr((string) $key); ?>" disabled />
				<input type="button" class="button button-cv_set-edit" value="<?php echo esc_attr__('Edit', 'wc-monitor'); ?>" name="cv_email_<?php echo esc_attr((string) $key); ?>" />
				<input type="button" class="button button-cv_set-delete" value="<?php echo esc_attr__('Delete', 'wc-monitor'); ?>" name="cv_email_<?php echo esc_attr((string) $key); ?>" />
			</div>
			<?php
		}
	}

	public function delete_item() {
		$this->authorize_ajax();

		$key = isset($_POST['key']) ? absint(wp_unslash($_POST['key'])) : -1;
		if ($key < 0 || !array_key_exists($key, $this->options)) {
			wp_send_json_error(array('message' => 'Invalid key'), 400);
		}

		unset($this->options[$key]);
		$updated = update_option('cv_status_emails', $this->options);

		wp_send_json_success(array('updated' => (bool) $updated));
	}

	public function update_item() {
		$this->authorize_ajax();

		$key = isset($_POST['key']) ? absint(wp_unslash($_POST['key'])) : -1;
		if ($key < 0 || !array_key_exists($key, $this->options)) {
			wp_send_json_error(array('message' => 'Invalid key'), 400);
		}

		$email = isset($_POST['value']) ? $this->sanitize_notification_email($_POST['value']) : false;
		if (false === $email) {
			wp_send_json_error(array('message' => 'Invalid email'), 400);
		}

		$this->options[$key] = $email;
		$updated = update_option('cv_status_emails', $this->options);

		wp_send_json_success(array('updated' => (bool) $updated));
	}

	public function add_item() {
		$this->authorize_ajax();

		$email = isset($_POST['value']) ? $this->sanitize_notification_email($_POST['value']) : false;
		if (false === $email) {
			wp_send_json_error(array('message' => 'Invalid email'), 400);
		}

		$this->options[] = $email;
		$this->options = array_values($this->options);
		update_option('cv_status_emails', $this->options);

		ob_start();
		$this->render_email_rows();
		$html = ob_get_clean();

		wp_send_json_success(array('html' => $html));
	}

	/**
	 * Whether WooCommerce appears active.
	 */
	private function is_woocommerce_active() {
		if (class_exists('WooCommerce')) {
			return true;
		}

		$active_plugins = (array) apply_filters('active_plugins', get_option('active_plugins', array()));
		if (in_array('woocommerce/woocommerce.php', $active_plugins, true)) {
			return true;
		}

		if (is_multisite()) {
			$network_plugins = (array) get_site_option('active_sitewide_plugins', array());
			return isset($network_plugins['woocommerce/woocommerce.php']);
		}

		return false;
	}

	/**
	 * Recipients suitable for wp_mail.
	 *
	 * @return string[]
	 */
	private function get_notification_recipients() {
		$recipients = array();
		foreach ($this->options as $email) {
			$email = sanitize_email($email);
			if ($email && is_email($email)) {
				$recipients[] = $email;
			}
		}
		return array_values(array_unique($recipients));
	}

	public function check_for_webhooks() {
		$recipients = $this->get_notification_recipients();
		if (empty($recipients)) {
			return;
		}

		$to = implode(',', $recipients);
		$headers = array('Content-Type: text/plain; charset=UTF-8');

		if ($this->is_woocommerce_active()) {
			delete_option('cv_status_wc_disabled_notified');

			$current = $this->get_webhooks();
			$previous = get_option('cs_webhooks_statuses', array());
			if (!is_array($previous)) {
				$previous = array();
			}

			$result_array = array_diff_assoc($current, $previous);
			update_option('cs_webhooks_statuses', $current);

			if (empty($result_array)) {
				return;
			}

			$message_lines = array();
			foreach ($result_array as $webhook_id => $status) {
				if ($status === 'active') {
					continue;
				}

				$name = 'Webhook #' . (int) $webhook_id;
				if (class_exists('WC_Webhook')) {
					try {
						$webhook = new WC_Webhook((int) $webhook_id);
						$webhook_name = $webhook->get_name();
						if (is_string($webhook_name) && $webhook_name !== '') {
							$name = $webhook_name;
						}
					} catch (Exception $e) {
						// Fall back to ID-based label.
					}
				}

				$message_lines[] = sanitize_text_field($name) . ' - Status: ' . sanitize_text_field($status);
			}

			if (!empty($message_lines)) {
				$subject = 'Webhook has been disabled';
				$message = implode("\n", $message_lines);
				wp_mail($to, $subject, $message, $headers);
			}
			return;
		}

		// WooCommerce inactive: notify once until it is active again.
		if (get_option('cv_status_wc_disabled_notified')) {
			return;
		}

		$subject = 'Woocommerce plugin has been disabled';
		$message = 'Woocommerce plugin has been disabled';
		if (wp_mail($to, $subject, $message, $headers)) {
			update_option('cv_status_wc_disabled_notified', 1);
		}
	}
}

CV_Check_Status::get_instance();
