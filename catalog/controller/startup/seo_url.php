<?php
namespace Opencart\Catalog\Controller\Startup;
/**
 * Class SeoUrl
 *
 * @package Opencart\Catalog\Controller\Startup
 */
class SeoUrl extends \Opencart\System\Engine\Controller {
	/**
	 * @var array<string, string>
	 */
	private array $data = [];

	/**
	 * Index
	 *
	 * @return null
	 */
	public function index() {
		// Add rewrite to URL class
		if ($this->config->get('config_seo_url')) {
			$this->url->addRewrite($this);

			$this->load->model('design/seo_url');

			// ELC: the home page lives at the site root. Old links such as /en-gb?route=common/home
			// (Google, bookmarks) are sent there permanently.
			if (($this->request->get['route'] ?? '') === 'common/home' && $this->request->server['REQUEST_METHOD'] == 'GET' && !array_diff(array_keys($this->request->get), ['route', 'language', '_route_']) && in_array(trim((string)($this->request->get['_route_'] ?? ''), '/'), ['', (string)($this->config->get('config_language') ?: $this->config->get('config_language_catalog'))], true)) {
				// config_language is only set later by startup/language, so fall back to the catalog default
				$this->response->redirect($this->url->link('common/home', 'language=' . ($this->config->get('config_language') ?: $this->config->get('config_language_catalog'))), 301);
			}

			// Decode URL
			if (isset($this->request->get['_route_'])) {
				// ELC: the server passes _route_ with a leading slash ("/en-gb/..."); trim it so the first part is not empty.
				$parts = explode('/', trim((string)$this->request->get['_route_'], '/'));

				// remove any empty arrays from trailing
				if (oc_strlen(end($parts)) == 0) {
					array_pop($parts);
				}

				foreach ($parts as $key => $value) {
					$seo_url_info = $this->model_design_seo_url->getSeoUrlByKeyword($value);

					if ($seo_url_info) {
						$this->request->get[$seo_url_info['key']] = html_entity_decode($seo_url_info['value'], ENT_QUOTES, 'UTF-8');

						unset($parts[$key]);
					}
				}

				// ELC: the old OpenCart 2 site used bare keywords ("/Some_Product", "/Parent/Child")
				// with no language or route part. Google and customers' bookmarks still hold
				// those links, so send them permanently to the matching new URL.
				if (!isset($this->request->get['route']) && !$parts) {
					$legacy = [
						'product_id'      => 'product/product',
						'path'            => 'product/category',
						'manufacturer_id' => 'product/manufacturer.info',
						'information_id'  => 'information/information'
					];

					foreach ($legacy as $legacy_key => $legacy_route) {
						if (isset($this->request->get[$legacy_key])) {
							$this->response->redirect($this->url->link($legacy_route, 'language=' . ($this->config->get('config_language') ?: $this->config->get('config_language_catalog')) . '&' . $legacy_key . '=' . $this->request->get[$legacy_key]), 301);
						}
					}
				}

				if (!isset($this->request->get['route'])) {
					$this->request->get['route'] = $this->config->get('action_default');
				}

				if ($parts) {
					$this->request->get['route'] = $this->config->get('action_error');
				}
			}
		}

		return null;
	}

	/**
	 * Rewrite
	 *
	 * @param string $link
	 *
	 * @return string
	 */
	public function rewrite(string $link): string {
		$url_info = parse_url(str_replace('&amp;', '&', $link));

		// Build the url
		$url = '';

		if ($url_info['scheme']) {
			$url .= $url_info['scheme'];
		}

		$url .= '://';

		if ($url_info['host']) {
			$url .= $url_info['host'];
		}

		if (isset($url_info['port'])) {
			$url .= ':' . $url_info['port'];
		}

		parse_str($url_info['query'], $query);

		// ELC: link the home page as the bare site root ("https://www.elc.lk/") instead of /en-gb?route=common/home
		$default_language = (string)($this->config->get('config_language') ?: $this->config->get('config_language_catalog'));

		if (($query['route'] ?? '') === 'common/home' && !array_diff(array_keys($query), ['route', 'language']) && in_array((string)($query['language'] ?? $default_language), [$default_language, ''], true)) {
			return $url . str_replace('index.php', '', $url_info['path']);
		}

		$language_id = $this->config->get('config_language_id');

		// Start changing the URL query into a path
		$paths = [];

		// Parse the query into its separate parts
		$parts = explode('&', $url_info['query']);

		foreach ($parts as $part) {
			$pair = explode('=', $part);

			if (isset($pair[0])) {
				$key = (string)$pair[0];
			}

			if (isset($pair[1])) {
				$value = (string)$pair[1];
			} else {
				$value = '';
			}

			$index = $key . '=' . $value;

			if (!isset($this->data[$language_id][$index])) {
				$this->data[$language_id][$index] = $this->model_design_seo_url->getSeoUrlByKeyValue((string)$key, (string)$value);
			}

			if ($this->data[$language_id][$index]) {
				$paths[] = $this->data[$language_id][$index];

				unset($query[$key]);
			}
		}

		$sort_order = [];

		foreach ($paths as $key => $value) {
			$sort_order[$key] = $value['sort_order'];
		}

		array_multisort($sort_order, SORT_ASC, $paths);

		// Build the path
		$url .= str_replace('/index.php', '', $url_info['path']);

		foreach ($paths as $result) {
			$url .= '/' . $result['keyword'];
		}

		// Rebuild the URL query
		if ($query) {
			$url .= '?' . str_replace(['%2F'], ['/'], http_build_query($query));
		}

		return $url;
	}
}
