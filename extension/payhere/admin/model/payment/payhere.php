<?php
namespace Opencart\Admin\Model\Extension\Payhere\Payment;

class Payhere extends \Opencart\System\Engine\Model {
	public function install(): void {
		$this->load->model('setting/setting');

		$defaults = [
			'payment_payhere_order_status_id'      => (int)$this->config->get('config_order_status_id'),
			'payment_payhere_pending_status_id'    => (int)$this->config->get('config_order_status_id'),
			'payment_payhere_canceled_status_id'   => (int)$this->config->get('config_order_status_id'),
			'payment_payhere_failed_status_id'     => (int)$this->config->get('config_order_status_id'),
			'payment_payhere_chargeback_status_id' => (int)$this->config->get('config_order_status_id'),
			'payment_payhere_status'               => 0,
			'payment_payhere_sort_order'           => 0,
			'payment_payhere_test'                 => 1,
			'payment_payhere_onsite_checkout'      => 0,
			'payment_payhere_total'                => 0
		];

		$this->model_setting_setting->editSetting('payment_payhere', $defaults);

		$this->addEvents();
	}

	public function uninstall(): void {
		$this->load->model('setting/setting');

		$this->model_setting_setting->deleteSetting('payment_payhere');

		$this->load->model('setting/event');

		$this->model_setting_event->deleteEventByCode('payhere_order_list_payment_status');
	}

	/**
	 * Register the admin event that adds the Payment Status column to Sales > Orders.
	 * Safe to call on every settings page load; it only inserts when missing.
	 *
	 * @return void
	 */
	public function addEvents(): void {
		$this->load->model('setting/event');

		if (!$this->model_setting_event->getEventByCode('payhere_order_list_payment_status')) {
			$this->model_setting_event->addEvent([
				'code'        => 'payhere_order_list_payment_status',
				'description' => 'PayHere: Payment Status column on the admin order list',
				'trigger'     => 'admin/view/sale/order_list/before',
				'action'      => 'extension/payhere/payment/payhere.orderListPaymentStatus',
				'status'      => 1,
				'sort_order'  => 0
			]);
		}
	}

	/**
	 * Payment method and status of the given orders.
	 *
	 * @param array<int> $order_ids
	 *
	 * @return array<int, array<string, mixed>> keyed by order_id
	 */
	public function getOrderPayments(array $order_ids): array {
		$order_ids = array_filter(array_map('intval', $order_ids));

		if (!$order_ids) {
			return [];
		}

		$query = $this->db->query("SELECT `order_id`, `order_status_id`, `payment_method` FROM `" . DB_PREFIX . "order` WHERE `order_id` IN (" . implode(',', $order_ids) . ")");

		$orders = [];

		foreach ($query->rows as $row) {
			$orders[(int)$row['order_id']] = $row;
		}

		return $orders;
	}
}

