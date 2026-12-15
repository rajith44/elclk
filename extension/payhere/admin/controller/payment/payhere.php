<?php
namespace Opencart\Admin\Controller\Extension\Payhere\Payment;

class Payhere extends \Opencart\System\Engine\Controller {
	public function index(): void {
		$this->load->language('extension/payhere/payment/payhere');

		// Sites that installed PayHere before the order-list event existed get it here
		if ($this->user->hasPermission('modify', 'extension/payhere/payment/payhere')) {
			$this->load->model('extension/payhere/payment/payhere');

			$this->model_extension_payhere_payment_payhere->addEvents();
		}

		$this->document->setTitle($this->language->get('heading_title'));

		$data['breadcrumbs'] = [];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('text_home'),
			'href' => $this->url->link('common/dashboard', 'user_token=' . $this->session->data['user_token'])
		];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('text_extension'),
			'href' => $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=payment')
		];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('heading_title'),
			'href' => $this->url->link('extension/payhere/payment/payhere', 'user_token=' . $this->session->data['user_token'])
		];

		$data['save'] = $this->url->link('extension/payhere/payment/payhere.save', 'user_token=' . $this->session->data['user_token']);
		$data['back'] = $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=payment');

		$data['text_payhere'] = $this->language->get('text_payhere');

		$fields = [
			'payment_payhere_merchant_id',
			'payment_payhere_secret',
			'payment_payhere_app_id',
			'payment_payhere_app_secret',
			'payment_payhere_status',
			'payment_payhere_onsite_checkout',
			'payment_payhere_test',
			'payment_payhere_total',
			'payment_payhere_order_status_id',
			'payment_payhere_pending_status_id',
			'payment_payhere_canceled_status_id',
			'payment_payhere_failed_status_id',
			'payment_payhere_chargeback_status_id',
			'payment_payhere_geo_zone_id',
			'payment_payhere_sort_order'
		];

		foreach ($fields as $field) {
			$data[$field] = $this->config->get($field);
		}

		$this->load->model('localisation/order_status');

		$data['order_statuses'] = $this->model_localisation_order_status->getOrderStatuses();

		$this->load->model('localisation/geo_zone');

		$data['geo_zones'] = $this->model_localisation_geo_zone->getGeoZones();

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('extension/payhere/payment/payhere', $data));
	}

	public function save(): void {
		$this->load->language('extension/payhere/payment/payhere');

		$json = [];

		if (!$this->user->hasPermission('modify', 'extension/payhere/payment/payhere')) {
			$json['error']['warning'] = $this->language->get('error_permission');
		}

		if (!isset($this->request->post['payment_payhere_merchant_id']) || !trim($this->request->post['payment_payhere_merchant_id'])) {
			$json['error']['merchant_id'] = $this->language->get('error_merchant_id');
		}

		if (!$json) {
			$this->load->model('setting/setting');

			$this->model_setting_setting->editSetting('payment_payhere', $this->request->post);

			$json['success'] = $this->language->get('text_success');
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/**
	 * Event: admin/view/sale/order_list/before
	 *
	 * Adds a Payment Status column to Sales > Orders. The core template is read and
	 * the column spliced in, so sale/order_list.twig itself stays untouched.
	 *
	 * @param string               $route
	 * @param array<string, mixed> $data
	 * @param string               $code
	 *
	 * @return void
	 */
	public function orderListPaymentStatus(string &$route, array &$data, string &$code): void {
		if (empty($data['orders'])) {
			return;
		}

		$file = DIR_TEMPLATE . 'sale/order_list.twig';

		$template = $code ?: (is_file($file) ? (string)file_get_contents($file) : '');

		$th_anchor = '{{ column_status }}</a></th>';
		$td_anchor = '<td>{{ order.order_status }}</td>';

		// Leave the list alone if the core template changed shape
		if (substr_count($template, $th_anchor) !== 1 || substr_count($template, $td_anchor) !== 1) {
			return;
		}

		$this->load->language('extension/payhere/payment/payhere', 'payhere');
		$this->load->model('extension/payhere/payment/payhere');

		$payments = $this->model_extension_payhere_payment_payhere->getOrderPayments(array_column($data['orders'], 'order_id'));

		foreach ($data['orders'] as &$order) {
			[$order['payment_status'], $order['payment_status_class']] = $this->getPaymentStatus($payments[(int)$order['order_id']] ?? []);
		}

		unset($order);

		$data['column_payment_status'] = $this->language->get('payhere_column_payment_status');

		$template = str_replace($th_anchor, $th_anchor . "\n          <th>{{ column_payment_status }}</th>", $template);
		$template = str_replace($td_anchor, $td_anchor . "\n              <td><span class=\"badge {{ order.payment_status_class }}\">{{ order.payment_status }}</span></td>", $template);
		$template = str_replace('colspan="9"', 'colspan="10"', $template);

		$code = $template;
	}

	/**
	 * @param array<string, mixed> $order order_id, order_status_id, payment_method
	 *
	 * @return array{0: string, 1: string} label and badge class
	 */
	private function getPaymentStatus(array $order): array {
		if (!$order) {
			return ['', ''];
		}

		$status_id = (int)$order['order_status_id'];

		// OpenCart 4 stores {"name":..,"code":..}; orders migrated from the old site hold plain text
		$method = json_decode((string)$order['payment_method'], true);
		$name = is_array($method) ? (string)($method['name'] ?? '') : (string)$order['payment_method'];
		$method_code = is_array($method) ? (string)($method['code'] ?? '') : '';

		if (str_starts_with($method_code, 'payhere') || stripos($name, 'payhere') !== false || stripos($name, 'Card / Mobile Wallet') !== false) {
			if (!$status_id) {
				return [$this->language->get('payhere_text_payment_not_paid'), 'bg-secondary'];
			}

			$map = [
				(int)$this->config->get('payment_payhere_pending_status_id')    => ['payhere_text_payment_pending', 'bg-warning text-dark'],
				(int)$this->config->get('payment_payhere_canceled_status_id')   => ['payhere_text_payment_canceled', 'bg-danger'],
				(int)$this->config->get('payment_payhere_failed_status_id')     => ['payhere_text_payment_failed', 'bg-danger'],
				(int)$this->config->get('payment_payhere_chargeback_status_id') => ['payhere_text_payment_chargeback', 'bg-danger']
			];

			// Refunded / Reversed
			$map[11] = ['payhere_text_payment_refunded', 'bg-info text-dark'];
			$map[12] = ['payhere_text_payment_refunded', 'bg-info text-dark'];

			// Denied / Expired / Voided: no payment was taken. Voided is what staff set on abandoned
			// checkout attempts (the customer left PayHere or the card was declined), which showed as "Paid"
			foreach ([8, 14, 16] as $unpaid_status_id) {
				if (!isset($map[$unpaid_status_id])) {
					$map[$unpaid_status_id] = ['payhere_text_payment_not_paid', 'bg-secondary'];
				}
			}

			if (isset($map[$status_id])) {
				return [$this->language->get($map[$status_id][0]), $map[$status_id][1]];
			}

			return [$this->language->get('payhere_text_payment_paid'), 'bg-success'];
		}

		if (strcasecmp(trim($name), 'POS') === 0) {
			return [$this->language->get('payhere_text_payment_pos'), 'bg-light text-dark'];
		}

		if ($method_code === 'cod.cod' || stripos($name, 'Cash On Delivery') !== false) {
			return [$this->language->get('payhere_text_payment_cod'), 'bg-light text-dark'];
		}

		if (str_starts_with($method_code, 'free_checkout')) {
			return [$this->language->get('payhere_text_payment_free'), 'bg-light text-dark'];
		}

		// Templates here are not auto-escaped
		return [htmlspecialchars($name, ENT_QUOTES, 'UTF-8'), 'bg-light text-dark'];
	}

	public function install(): void {
		$this->load->model('extension/payhere/payment/payhere');

		$this->model_extension_payhere_payment_payhere->install();
	}

	public function uninstall(): void {
		$this->load->model('extension/payhere/payment/payhere');

		if (method_exists($this->model_extension_payhere_payment_payhere, 'uninstall')) {
			$this->model_extension_payhere_payment_payhere->uninstall();
		}
	}
}

