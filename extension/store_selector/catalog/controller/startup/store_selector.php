<?php

namespace Opencart\Catalog\Controller\Extension\StoreSelector\Startup;

/**

 * Class StoreSelector

 *

 * @package Opencart\Catalog\Controller\Extension\StoreSelector\Startup

 */

class StoreSelector extends \Opencart\System\Engine\Controller {

	/**

	 * @return void

	 */

	public function index(): void {

		if (!$this->config->get('module_store_selector_status')) {

			return;

		}



		/*
		 * Admin edits an order through a Catalog instance that
		 * admin/model/setting/store.php builds from inside the Admin application.
		 * Its startup actions run at step 1, but the api/ route is only assigned at
		 * step 3 (admin/controller/sale/order.php), so the route check below sees
		 * action_default instead and answers the admin's order AJAX with a redirect
		 * to the region gateway — the status change is silently lost.
		 *
		 * createStoreInstance() sets the *config* value 'application' to Catalog, so
		 * only the PHP constant distinguishes the two; it stays Admin for the whole
		 * admin request. Choosing a region is a storefront concern, so stop here
		 * unless this process really is serving the storefront.
		 */
		if (!defined('APPLICATION') || APPLICATION !== 'Catalog') {
			return;
		}



		$this->load->model('extension/store_selector/module/store_selector');



		$model = $this->model_extension_store_selector_module_store_selector;



		$route = $this->request->get['route'] ?? $this->config->get('action_default');



		$ignore = [

			'extension/store_selector/store/gateway',

			'extension/store_selector/store/select',

			'extension/contact_stores/contact',

			// Newsletter emails link here; recipients often have no region cookie yet

			'marketing/newsletter.unsubscribe',

			'marketing/newsletter.subscribe',

			'journal3/newsletter.send',

			// PayHere's server posts the payment result here with no region cookie;
			// redirecting it to the gateway means paid orders are never confirmed

			'extension/payhere/payment/payhere.callback',

			'common/maintenance',

			'error/not_found'

		];



		if (str_starts_with($route, 'api/') || in_array($route, $ignore, true)) {

			return;

		}

		// ELC (2026-12-16): link-preview and search bots (WhatsApp, Facebook, Google ...) never
		// carry the region cookie, so they were sent to the "Choose Your Store" page and every
		// shared category/product link showed that page's title instead of the item and its
		// image. Serve them the page they asked for, without choosing a region for them.
		if ($this->isBot()) {

			return;

		}



		if (!empty($this->request->get['change_location'])) {

			$model->clearRegionCookie();

			unset($this->session->data['store_selector_country']);



			$this->redirectToGateway();



			return;

		}



		$selected = $model->getSelectedRegion();

		$host_region = $model->detectRegionByHost();



		if ($selected !== '') {

			if ($host_region !== '' && $host_region !== $selected) {

				$target = $model->getRegionUrl($selected);



				if ($target !== '' && $model->normalizeHost($target) !== $model->getCurrentHost()) {

					$this->response->redirect($target);

				}

			}



			return;

		}



		// Always ask: show store picker, never auto-detect IP or assign by domain.

		if (!$model->usesGeoRedirect()) {

			$this->redirectToGateway();



			return;

		}



		// Geo mode: detect IP and redirect to matching store when possible.

		$country = $model->detectCountryCode();

		$geo_region = $model->countryToRegion($country);



		if ($geo_region !== '') {

			$model->setRegionCookie($geo_region);



			$target = $model->getRegionUrl($geo_region);



			if ($target !== '' && $model->normalizeHost($target) !== $model->getCurrentHost()) {

				$this->response->redirect($target);

			}



			return;

		}



		$sl_host = $model->normalizeHost($model->getRegionUrl(\Opencart\Catalog\Model\Extension\StoreSelector\Module\StoreSelector::REGION_LK));



		if ($model->getCurrentHost() === $sl_host) {

			$this->redirectToGateway();



			return;

		}



		if ($host_region !== '') {

			$model->setRegionCookie($host_region);



			return;

		}



		$this->redirectToGateway();

	}



	/**

	 * @return bool

	 */

	private function isBot(): bool {

		$agent = (string)($this->request->server['HTTP_USER_AGENT'] ?? '');

		return $agent !== '' && (bool)preg_match('/facebookexternalhit|facebot|meta-externalagent|whatsapp|twitterbot|linkedinbot|slackbot|telegrambot|discordbot|skypeuripreview|viber|pinterest|redditbot|embedly|iframely|applebot|googlebot|google-inspectiontool|adsbot-google|bingbot|duckduckbot|yandex|baiduspider|snapchat/i', $agent);

	}



	/**

	 * @return void

	 */

	private function redirectToGateway(): void {

		$this->response->redirect($this->url->link('extension/store_selector/store/gateway', 'language=' . $this->config->get('config_language')));

	}

}


