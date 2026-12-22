<?php
namespace Fcommerce\Admin\Controller\Extension\TiktokPixel\Analytics;

use Fcommerce\System\Library\SettingForm;

/**
 * Class TiktokPixel
 *
 * Settings, for each store
 */
class TiktokPixel extends \Fcommerce\System\Engine\Controller {
	private const ROUTE = 'extension/tiktok_pixel/analytics/tiktok_pixel';
	private const CODE = 'analytics_tiktok_pixel';

	/**
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	private function tabs(): array {
		return [
			'general' => [
				'analytics_tiktok_pixel_status'  => ['type' => 'switch'],
				'analytics_tiktok_pixel_pixel'   => ['type' => 'text', 'required' => true],
				'analytics_tiktok_pixel_item_id' => ['type' => 'select', 'options' => ['product_id' => $this->language->get('text_product_id'), 'model' => $this->language->get('text_model')]]
			],
			'server' => [
				'analytics_tiktok_pixel_token'  => ['type' => 'secret'],
				'analytics_tiktok_pixel_server' => ['type' => 'select', 'options' => ['purchase' => $this->language->get('text_purchase'), 'all' => $this->language->get('text_every')], 'default' => 'all'],
				'analytics_tiktok_pixel_test'   => ['type' => 'text']
			]
		];
	}

	/**
	 * Index
	 *
	 * @return void
	 */
	public function index(): void {
		$this->load->language(self::ROUTE);

		$this->document->setTitle($this->language->get('heading_title'));

		$store_id = (int)($this->request->get['store_id'] ?? 0);
		$token = 'user_token=' . $this->session->data['user_token'];

		$data['breadcrumbs'] = [
			['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token)],
			['text' => $this->language->get('text_extension'), 'href' => $this->url->link('plugin/extension', $token . '&type=analytics')],
			['text' => $this->language->get('heading_title'), 'href' => $this->url->link(self::ROUTE, $token . '&store_id=' . $store_id)]
		];

		$this->load->model('setting/store');
		$this->load->model('setting/setting');

		$data['stores'] = array_merge([['store_id' => 0, 'name' => $this->config->get('config_name')]], $this->model_setting_store->getStores());
		$data['store_id'] = $store_id;
		$data['store_url'] = $this->url->link(self::ROUTE, $token . '&store_id=', true);

		$data['setting_tabs'] = SettingForm::build($this->language, $this->tabs(), $this->model_setting_setting->getSetting(self::CODE, $store_id), self::CODE . '_');

		$data['save'] = $this->url->link(self::ROUTE . '.save', $token . '&store_id=' . $store_id);
		$data['back'] = $this->url->link('plugin/extension', $token . '&type=analytics');
		$data['test'] = $this->url->link(self::ROUTE . '.test', $token . '&store_id=' . $store_id, true);

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view(self::ROUTE, $data));
	}

	/**
	 * Save
	 *
	 * @return void
	 */
	public function save(): void {
		$this->load->language(self::ROUTE);
		$this->load->model('setting/setting');

		$store_id = (int)($this->request->get['store_id'] ?? 0);

		$json = [];

		if (!$this->user->hasPermission('modify', self::ROUTE)) {
			$json['error']['warning'] = $this->language->get('error_permission');
		}

		$values = SettingForm::values($this->tabs(), $this->request->post, $this->model_setting_setting->getSetting(self::CODE, $store_id));

		if (!isset($json['error']['warning']) && ($values['analytics_tiktok_pixel_status'] || $values['analytics_tiktok_pixel_pixel'] !== '') && !preg_match('/^[A-Z0-9]{15,30}$/', $values['analytics_tiktok_pixel_pixel'])) {
			$json['error']['analytics_tiktok_pixel_pixel'] = $this->language->get('error_pixel');
		}

		if (!$json) {
			$this->model_setting_setting->editSetting(self::CODE, $values, $store_id);

			$json['success'] = $this->language->get('text_success');
		} elseif (!isset($json['error']['warning'])) {
			$json['error']['warning'] = $this->language->get('error_warning');
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/**
	 * Send a test event with the saved settings
	 *
	 * @return void
	 */
	public function test(): void {
		$this->load->language(self::ROUTE);
		$this->load->model('setting/setting');

		$json = [];

		$setting = $this->model_setting_setting->getSetting(self::CODE, (int)($this->request->get['store_id'] ?? 0));

		if (!$this->user->hasPermission('modify', self::ROUTE)) {
			$json['error'] = $this->language->get('error_permission');
		} elseif (empty($setting[self::CODE . '_token']) || empty($setting[self::CODE . '_pixel']) || empty($setting[self::CODE . '_test'])) {
			$json['error'] = $this->language->get('error_test');
		} else {
			$client = new \Fcommerce\System\Library\Extension\TiktokPixel\TiktokPixelClient($setting[self::CODE . '_pixel'], html_entity_decode($setting[self::CODE . '_token'], ENT_QUOTES, 'UTF-8'), $setting[self::CODE . '_test']);

			$error = $client->send(['event' => 'purchase', 'id' => 'test-' . time(), 'order_id' => 'TEST', 'value' => 1.0, 'currency' => 'EUR', 'items' => [['product_id' => 1, 'model' => 'TEST', 'name' => 'Test', 'brand' => '', 'category' => '', 'price' => 1.0, 'quantity' => 1]]], ['email' => 'test@example.com', 'ip' => '1.1.1.1', 'user_agent' => 'Mozilla/5.0 (test)'], HTTP_CATALOG, 'product_id');

			if ($error === '') {
				$json['success'] = $this->language->get('text_tested');
			} else {
				$json['error'] = htmlspecialchars($error, ENT_QUOTES, 'UTF-8');
			}
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/**
	 * Install
	 *
	 * @return void
	 */
	public function install(): void {
		if (!$this->user->hasPermission('modify', 'extension/analytics')) {
			return;
		}

		$this->load->model('setting/event');

		$this->model_setting_event->deleteEventByCode('tiktok_pixel');

		$this->model_setting_event->addEvent([
			'code'        => 'tiktok_pixel',
			'description' => 'Sends the purchase of new orders',
			'trigger'     => 'catalog/model/checkout/order.addHistory/after',
			'action'      => 'extension/tiktok_pixel/event/tiktok_pixel',
			'status'      => 1,
			'sort_order'  => 50
		]);
	}

	/**
	 * Uninstall
	 *
	 * @return void
	 */
	public function uninstall(): void {
		if ($this->user->hasPermission('modify', 'extension/analytics')) {
			$this->load->model('setting/event');

			$this->model_setting_event->deleteEventByCode('tiktok_pixel');
		}
	}
}
