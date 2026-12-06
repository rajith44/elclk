<?php
namespace Opencart\Catalog\Controller\Event;
/**
 * Class Newsletter
 *
 * Keeps oc_newsletter_subscriber, the list newsletter campaigns send to, in step with
 * every place a shopper can opt in or out. Registered by the admin newsletter page
 * (admin/model/marketing/newsletter.php installSync()).
 *
 * @package Opencart\Catalog\Controller\Event
 */
class Newsletter extends \Opencart\System\Engine\Controller {
	/**
	 * Journal 3 Subscribe
	 *
	 * Trigger: catalog/model/journal3/newsletter.subscribe/after
	 *
	 * @param string $route
	 * @param array  $args   [email, name]
	 * @param mixed  $output
	 *
	 * @return void
	 */
	public function journal3Subscribe(string &$route, array &$args, mixed &$output): void {
		$this->load->model('marketing/newsletter');

		$this->model_marketing_newsletter->setStatus((string)($args[0] ?? ''), 1, (string)($args[1] ?? ''));
	}

	/**
	 * Journal 3 Unsubscribe
	 *
	 * Trigger: catalog/model/journal3/newsletter.unsubscribe/after
	 *
	 * @param string $route
	 * @param array  $args   [email]
	 * @param mixed  $output
	 *
	 * @return void
	 */
	public function journal3Unsubscribe(string &$route, array &$args, mixed &$output): void {
		$this->load->model('marketing/newsletter');

		$this->model_marketing_newsletter->setStatus((string)($args[0] ?? ''), 0);
	}

	/**
	 * Add Customer
	 *
	 * Trigger: catalog/model/account/customer.addCustomer/after
	 *
	 * @param string $route
	 * @param array  $args   [customer data]
	 * @param mixed  $output customer_id
	 *
	 * @return void
	 */
	public function addCustomer(string &$route, array &$args, mixed &$output): void {
		$data = $args[0] ?? [];

		if (!empty($data['newsletter']) && !empty($data['email'])) {
			$this->load->model('marketing/newsletter');

			$this->model_marketing_newsletter->setStatus((string)$data['email'], 1, trim(($data['firstname'] ?? '') . ' ' . ($data['lastname'] ?? '')));
		}
	}

	/**
	 * Edit Newsletter
	 *
	 * Trigger: catalog/model/account/customer.editNewsletter/after
	 *
	 * @param string $route
	 * @param array  $args   [customer_id, newsletter]
	 * @param mixed  $output
	 *
	 * @return void
	 */
	public function editNewsletter(string &$route, array &$args, mixed &$output): void {
		$this->load->model('account/customer');

		$customer_info = $this->model_account_customer->getCustomer((int)($args[0] ?? 0));

		if ($customer_info) {
			$this->load->model('marketing/newsletter');

			$this->model_marketing_newsletter->setStatus($customer_info['email'], !empty($args[1]) ? 1 : 0, trim($customer_info['firstname'] . ' ' . $customer_info['lastname']));
		}
	}
}
