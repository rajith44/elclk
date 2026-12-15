<?php
namespace Opencart\Admin\Controller\Catalog;

class Sync extends \Opencart\System\Engine\Controller {
	/**
	 * Check Install
	 *
	 * @return void
	 */
	private function checkInstall(): void {
		$sync_log_table = $this->db->query("SHOW TABLES LIKE '" . DB_PREFIX . "pos_sync_log'");
		$sync_log_detail_table = $this->db->query("SHOW TABLES LIKE '" . DB_PREFIX . "pos_sync_log_detail'");

		if (!$sync_log_table->num_rows || !$sync_log_detail_table->num_rows) {
			$this->install();
		}

		// Runs on every load: the tables predate these settings, so an install that
		// already has the tables would otherwise never get them.
		$this->installSettings();

		// ELC: option values (100g / 200g ...) are separate POS items with their own barcode, so
		// they get a SKU of their own (entered on the product form) for the sync to match
		$query = $this->db->query("SHOW COLUMNS FROM `" . DB_PREFIX . "product_option_value` LIKE 'sku'");

		if (!$query->num_rows) {
			$this->db->query("ALTER TABLE `" . DB_PREFIX . "product_option_value` ADD `sku` VARCHAR(64) NOT NULL DEFAULT '' AFTER `option_value_id`, ADD INDEX `sku` (`sku`)");
		}
	}

	/**
	 * Seed the POS endpoint and token as settings if they are not there yet, so
	 * they can be rotated from the database rather than from the source.
	 *
	 * @return void
	 */
	private function installSettings(): void {
		$defaults = [
			'config_pos_sync_url'   => 'https://printacake-api.retailmaster.lk/api/app/stock-list',
			'config_pos_sync_token' => ''
		];

		foreach ($defaults as $key => $value) {
			$query = $this->db->query("SELECT COUNT(*) AS `total` FROM `" . DB_PREFIX . "setting` WHERE `key` = '" . $this->db->escape($key) . "'");

			if (!$query->row['total']) {
				$this->db->query("INSERT INTO `" . DB_PREFIX . "setting` SET `store_id` = 0, `code` = 'config', `key` = '" . $this->db->escape($key) . "', `value` = '" . $this->db->escape($value) . "', `serialized` = 0");
			}
		}
	}

	/**
	 * Install
	 *
	 * @return void
	 */
	public function install(): void {
		$this->installSettings();

		$sql_file = __DIR__ . '/../../../install_sync.sql';

		if (file_exists($sql_file)) {
			$lines = file($sql_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

			$sql = '';

			foreach ($lines as $line) {
				if ($line && (substr($line, 0, 2) != '--') && (substr($line, 0, 1) != '#')) {
					$sql .= $line;

					if (preg_match('/;\s*$/', $line)) {
						$sql = str_replace("`oc_", "`" . DB_PREFIX, $sql);
						$this->db->query($sql);
						$sql = '';
					}
				}
			}
		}
	}

	/**
	 * Index
	 *
	 * @return void
	 */
	public function index(): void {
		$this->checkInstall();

		$this->load->language('catalog/sync');

		$this->document->setTitle($this->language->get('heading_title'));

		$data['breadcrumbs'] = [];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('text_home'),
			'href' => $this->url->link('common/dashboard', 'user_token=' . $this->session->data['user_token'])
		];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('heading_title'),
			'href' => $this->url->link('catalog/sync', 'user_token=' . $this->session->data['user_token'])
		];

		$this->load->model('catalog/sync');

		// Get sync logs
		$data['sync_logs'] = [];
		$results = $this->model_catalog_sync->getSyncLogs(['limit' => 50]);

		foreach ($results as $result) {
			$data['sync_logs'][] = [
				'sync_log_id'     => $result['sync_log_id'],
				'sync_date'       => date($this->language->get('date_format_short') . ' ' . $this->language->get('time_format'), strtotime($result['sync_date'])),
				'status'          => $result['status'],
				'total_items'     => $result['total_items'],
				'updated_products' => $result['updated_products'],
				'updated_options' => $result['updated_options'],
				'skipped_items'   => $result['skipped_items'],
				'error_count'     => $result['error_count'],
				'execution_time'  => $result['execution_time'],
				'view'            => $this->url->link('catalog/sync.view', 'user_token=' . $this->session->data['user_token'] . '&sync_log_id=' . $result['sync_log_id'])
			];
		}

		$data['user_token'] = $this->session->data['user_token'];
		$data['sync'] = $this->url->link('catalog/sync.sync', 'user_token=' . $this->session->data['user_token'], true);

		// ELC: the POS API needs a Bearer token; without one every sync failed with "Invalid API response"
		$data['pos_sync_url'] = (string)$this->config->get('config_pos_sync_url');
		$data['pos_sync_token_set'] = (bool)$this->config->get('config_pos_sync_token');
		$data['save_settings'] = $this->url->link('catalog/sync.saveSettings', 'user_token=' . $this->session->data['user_token'], true);

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('catalog/sync', $data));
	}

	/**
	 * Save Settings
	 *
	 * ELC: stores the POS API token in oc_setting. Only the token is posted: the host blocks
	 * any POST containing "://", so the endpoint URL stays a database setting.
	 *
	 * @return void
	 */
	public function saveSettings(): void {
		$this->load->language('catalog/sync');

		$json = [];

		if (!$this->user->hasPermission('modify', 'catalog/sync')) {
			$json['error'] = $this->language->get('error_permission');
		}

		$token = trim((string)($this->request->post['pos_sync_token'] ?? ''));

		if (!$json && !preg_match('/^[A-Za-z0-9._\-]{20,2048}$/', $token)) {
			$json['error'] = $this->language->get('error_token');
		}

		if (!$json) {
			$this->load->model('setting/setting');

			$this->model_setting_setting->editValue('config', 'config_pos_sync_token', $token);

			$json['success'] = $this->language->get('text_token_saved');
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/**
	 * View Log Details
	 *
	 * @return void
	 */
	public function view(): void {
		$this->load->language('catalog/sync');

		$this->document->setTitle($this->language->get('heading_title'));

		$data['breadcrumbs'] = [];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('text_home'),
			'href' => $this->url->link('common/dashboard', 'user_token=' . $this->session->data['user_token'])
		];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('heading_title'),
			'href' => $this->url->link('catalog/sync', 'user_token=' . $this->session->data['user_token'])
		];

		$this->load->model('catalog/sync');

		if (isset($this->request->get['sync_log_id'])) {
			$sync_log = $this->model_catalog_sync->getSyncLog($this->request->get['sync_log_id']);

			if ($sync_log) {
				$data['sync_log'] = $sync_log;
				$data['sync_log']['sync_date'] = date($this->language->get('date_format_short') . ' ' . $this->language->get('time_format'), strtotime($sync_log['sync_date']));

				// Get log details
				$data['log_details'] = [];
				$details = $this->model_catalog_sync->getSyncLogDetails($this->request->get['sync_log_id']);

				foreach ($details as $detail) {
					$data['log_details'][] = [
						'sku'          => $detail['sku'],
						'product_name' => $detail['product_name'],
						'action'       => $detail['action'],
						'message'      => $detail['message'],
						'old_quantity' => $detail['old_quantity'],
						'new_quantity' => $detail['new_quantity'],
						'old_price'    => $detail['old_price'] ? $this->currency->format($detail['old_price'], $this->config->get('config_currency')) : '',
						'new_price'    => $detail['new_price'] ? $this->currency->format($detail['new_price'], $this->config->get('config_currency')) : '',
						'log_date'     => date($this->language->get('date_format_short') . ' ' . $this->language->get('time_format'), strtotime($detail['log_date']))
					];
				}
			} else {
				$data['error_warning'] = $this->language->get('error_log_not_found');
			}
		} else {
			$data['error_warning'] = $this->language->get('error_log_not_found');
		}

		$data['back'] = $this->url->link('catalog/sync', 'user_token=' . $this->session->data['user_token']);
		$data['user_token'] = $this->session->data['user_token'];

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('catalog/sync_view', $data));
	}

	/**
	 * Sync
	 *
	 * @return void
	 */
	public function sync(): void {
		$this->load->language('catalog/sync');

		$json = [];

		if (!$this->user->hasPermission('modify', 'catalog/sync')) {
			$json['error'] = $this->language->get('error_permission');
		}

		if (!isset($json['error'])) {
			$this->checkInstall();

			$this->load->model('catalog/sync');
			$this->load->model('catalog/product');

			$start_time = microtime(true);

			// Create sync log
			$sync_log_id = $this->model_catalog_sync->addSyncLog([
				'status' => 'running',
				'total_items' => 0
			]);

			$updated_products = 0;
			$updated_options = 0;
			$skipped_items = 0;
			$error_count = 0;
			$errors = [];

			// products whose option values were synced; their stock is the sum of those values
			$option_products = [];

			try {
				// POS API call
				$curl = curl_init();

				/*
				 * Endpoint and token come from oc_setting so they can be rotated without
				 * a code change. The previous hard-coded host, api-printacake.posbill.net,
				 * no longer resolves — every sync against it failed — so the default here
				 * is the host the old system used, which does respond.
				 */
				$api_url = (string)$this->config->get('config_pos_sync_url');
				$api_token = (string)$this->config->get('config_pos_sync_token');

				if (!$api_url) {
					$api_url = 'https://printacake-api.retailmaster.lk/api/app/stock-list';
				}

				$headers = [];

				if ($api_token) {
					$headers[] = 'Authorization: Bearer ' . $api_token;
				}

				curl_setopt_array($curl, array(
					CURLOPT_URL => $api_url,
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_ENCODING => '',
					CURLOPT_MAXREDIRS => 10,
					CURLOPT_TIMEOUT => 120,
					CURLOPT_CONNECTTIMEOUT => 15,
					CURLOPT_FOLLOWLOCATION => true,
					CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
					CURLOPT_CUSTOMREQUEST => 'GET',
					CURLOPT_HTTPHEADER => $headers,
				));

				$response = curl_exec($curl);
				$curl_error = curl_error($curl);
				$http_code = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
				curl_close($curl);

				if ($curl_error) {
					throw new \Exception('CURL Error: ' . $curl_error);
				}

				// ELC: say plainly when the API refuses the token instead of "Invalid API response"
				if ($http_code == 401 || $http_code == 403) {
					throw new \Exception(sprintf($this->language->get('error_unauthorized'), $http_code));
				}

				$results_array = json_decode($response, true);

				if (!isset($results_array['data']) || !is_array($results_array['data'])) {
					throw new \Exception('Invalid API response');
				}

				$total_items = count($results_array['data']);

				// Update total items
				$this->model_catalog_sync->updateSyncLog($sync_log_id, ['total_items' => $total_items]);

				foreach ($results_array['data'] as $item) {
					$name = ltrim($item['name'] ?? '');
					$sku = trim((string)($item['barcode'] ?? ''));
					$category = ltrim($item['category'] ?? '');
					$sub_category = ltrim($item['subCategory'] ?? '');
					$unit = $item['unit'] ?? '';
					// ELC: the POS reports oversold items as negative stock; the website shows that as 0
					$stock = max(0, (int)($item['stock'] ?? 0));
					$price = isset($item['price']) ? (float)$item['price'] : 0.0;
					$status = $item['status'] ?? '';

					if (empty($sku)) {
						$skipped_items++;
						$this->model_catalog_sync->addSyncLogDetail($sync_log_id, [
							'sku' => $sku,
							'product_name' => $name,
							'action' => 'skipped',
							'message' => 'SKU is empty'
						]);
						continue;
					}

					if ($status != 'Active') {
						$skipped_items++;
						$this->model_catalog_sync->addSyncLogDetail($sync_log_id, [
							'sku' => $sku,
							'product_name' => $name,
							'action' => 'skipped',
							'message' => 'Product status is not Active'
						]);
						continue;
					}

					// ELC: a barcode set on option values (e.g. the 100g size) updates that value's stock and price
					$product_options = $this->model_catalog_sync->getProductOptionsBySKU($sku);

					if (count($product_options) > 1) {
						$skipped_items++;
						$this->model_catalog_sync->addSyncLogDetail($sync_log_id, [
							'sku' => $sku,
							'product_name' => $name,
							'action' => 'skipped',
							'message' => sprintf('SKU is used by %d product option values (product IDs %s) - fix the duplicate SKU', count($product_options), implode(', ', array_unique(array_column($product_options, 'product_id'))))
						]);
						continue;
					}

					if ($product_options) {
						$product_option = $product_options[0];

						$old_qty = (int)$product_option['quantity'];
						$old_price_opt = (float)$product_option['price'];

						// a "+" option price is the full price of that size (old-site pricing rule), so only those follow the POS price
						$new_price_opt = ($price > 0 && in_array($product_option['price_prefix'], ['+', ''])) ? $price : 0;

						$this->model_catalog_sync->updateProductOptionQuantity((int)$product_option['product_option_value_id'], $stock, $new_price_opt);

						$option_products[(int)$product_option['product_id']] = true;

						$updated_options++;

						$this->model_catalog_sync->addSyncLogDetail($sync_log_id, [
							'sku' => $sku,
							'product_name' => trim(($product_option['product_name'] ?? '') . ' - ' . ($product_option['option_value_name'] ?? '')),
							'action' => 'updated_option',
							'message' => 'Product option updated',
							'old_quantity' => $old_qty,
							'new_quantity' => $stock,
							'old_price' => $old_price_opt,
							'new_price' => $new_price_opt ?: $old_price_opt
						]);
					}

					// Check if product exists by SKU
					$products = $this->model_catalog_sync->getProductsBySKU($sku);

					// ELC: a barcode shared by different website products can't be applied safely
					if (count($products) > 1) {
						$skipped_items++;
						$this->model_catalog_sync->addSyncLogDetail($sync_log_id, [
							'sku' => $sku,
							'product_name' => $name,
							'action' => 'skipped',
							'message' => sprintf('SKU is used by %d website products (IDs %s) - fix the duplicate SKU', count($products), implode(', ', array_column($products, 'product_id')))
						]);
						continue;
					}

					$product = $products[0] ?? [];

					if ($product && !empty($product['product_id'])) {
						$product_id = $product['product_id'];
						$web_qty = (int)$product['quantity'];
						$product_price = (float)$product['price'];
						$product_name = $product['name'];

						$old_price = $product_price;
						$old_quantity = $web_qty;

						// Update price if different
						if ($price > 0 && abs($product_price - $price) > 0.01) {
							$this->model_catalog_sync->updateProductPrice($product_id, $price);
						}

						// Update quantity if different
						if ($web_qty != $stock) {
							$this->model_catalog_sync->updateProductQuantity($product_id, $stock);
						}

						$updated_products++;

						$this->model_catalog_sync->addSyncLogDetail($sync_log_id, [
							'sku' => $sku,
							'product_name' => $product_name,
							'action' => 'updated',
							'message' => 'Product updated',
							'old_quantity' => $old_quantity,
							'new_quantity' => $stock,
							'old_price' => $old_price,
							'new_price' => $price
						]);
					} elseif (!$product_options) {
						$skipped_items++;
						$this->model_catalog_sync->addSyncLogDetail($sync_log_id, [
							'sku' => $sku,
							'product_name' => $name,
							'action' => 'skipped',
							'message' => 'Product not found in database'
						]);
					}
				}

				// ELC: the product page and cart check the product's own stock too, so it becomes the total of its synced sizes
				foreach (array_keys($option_products) as $product_id) {
					$this->model_catalog_sync->updateProductQuantityFromOptions($product_id);
				}

				$end_time = microtime(true);
				$execution_time = round($end_time - $start_time, 2);

				// Update sync log
				$this->model_catalog_sync->updateSyncLog($sync_log_id, [
					'status' => 'completed',
					'updated_products' => $updated_products,
					'updated_options' => $updated_options,
					'skipped_items' => $skipped_items,
					'error_count' => $error_count,
					'execution_time' => $execution_time
				]);

				$json['success'] = sprintf($this->language->get('text_sync_success'), $updated_products, $updated_options, $skipped_items);
				$json['redirect'] = $this->url->link('catalog/sync', 'user_token=' . $this->session->data['user_token'], true);

			} catch (\Exception $e) {
				$error_count++;
				$errors[] = $e->getMessage();

				$end_time = microtime(true);
				$execution_time = round($end_time - $start_time, 2);

				$this->model_catalog_sync->updateSyncLog($sync_log_id, [
					'status' => 'error',
					'error_count' => $error_count,
					'error_message' => implode('; ', $errors),
					'execution_time' => $execution_time
				]);

				$json['error'] = $this->language->get('error_sync') . ': ' . $e->getMessage();
			}
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}
}

