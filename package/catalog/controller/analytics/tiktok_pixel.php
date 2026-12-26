<?php
namespace Fcommerce\Catalog\Controller\Extension\TiktokPixel\Analytics;

use Fcommerce\System\Library\Extension\TiktokPixel\TiktokPixelClient;
use Fcommerce\System\Library\Storefront;

/**
 * Class TiktokPixel
 *
 * The code in the head of each page, which the shop keeps back until the visitor accepts cookies, and the address where the
 * page sends the same events for the server to pass on.
 */
class TiktokPixel extends \Fcommerce\System\Engine\Controller {
	// "purchase" is not here: the server sends it by itself, from the order
	private const EVENTS = ['page_view', 'view_item', 'search', 'add_to_cart', 'add_to_wishlist', 'begin_checkout', 'add_payment_info', 'sign_up', 'contact'];

	/**
	 * Index
	 *
	 * @return string
	 */
	public function index(): string {
		$data['pixel'] = (string)$this->config->get('analytics_tiktok_pixel_pixel');

		if ($data['pixel'] === '') {
			return '';
		}

		$data['config'] = [
			'item'   => (string)$this->config->get('analytics_tiktok_pixel_item_id') ?: 'product_id',
			'names'  => TiktokPixelClient::NAMES,
			'page'   => bin2hex(random_bytes(10)),
			'server' => $this->config->get('analytics_tiktok_pixel_token') && $this->config->get('analytics_tiktok_pixel_server') != 'purchase' ? $this->url->link('extension/tiktok_pixel/analytics/tiktok_pixel.event', '', true) : '',
			'events' => self::EVENTS
		];

		return $this->load->view('extension/tiktok_pixel/analytics/tiktok_pixel', $data);
	}

	/**
	 * An event from the page
	 *
	 * @return void
	 */
	public function event(): void {
		$body = (string)file_get_contents('php://input', false, null, 0, 32768);

		$event = json_decode($body, true);

		$origin = (string)($this->request->server['HTTP_ORIGIN'] ?? '');

		// Since f-commerce 3.2 a visitor can say yes to one kind of cookies, and the owner says which one this is
		$valid = is_array($event)
			&& in_array($event['event'] ?? '', self::EVENTS, true)
			&& is_string($event['id'] ?? null) && preg_match('/^[\w-]{6,64}$/', $event['id'])
			&& ($origin === '' || parse_url($origin, PHP_URL_HOST) === parse_url((string)$this->config->get('config_url'), PHP_URL_HOST))
			&& $this->config->get('analytics_tiktok_pixel_status') && $this->config->get('analytics_tiktok_pixel_token') && $this->config->get('analytics_tiktok_pixel_server') != 'purchase'
			&& Storefront::consent($this->config, $this->request, method_exists(Storefront::class, 'kind') ? Storefront::kind($this->config, 'tiktok_pixel') : '') === true;

		// No visitor does this much, a script does
		$count = (int)($this->session->data['tiktok_pixel_count'] ?? 0);

		$ip = function_exists('fc_get_ip') ? fc_get_ip() : (string)($this->request->server['REMOTE_ADDR'] ?? '');

		// A script without cookies starts a new visit every time, so the address counts too. Many people can share one.
		if ($valid && $count < 500 && (!function_exists('fc_rate_limit') || fc_rate_limit($this->cache, 'tiktok_pixel.' . $ip, 600, 600))) {
			$this->session->data['tiktok_pixel_count'] = $count + 1;

			$items = [];

			foreach (array_slice((array)($event['items'] ?? []), 0, 100) as $item) {
				$items[] = [
					'product_id' => (int)($item['product_id'] ?? 0),
					'model'      => mb_substr((string)($item['model'] ?? ''), 0, 64),
					'name'       => mb_substr((string)($item['name'] ?? ''), 0, 255),
					'brand'      => mb_substr((string)($item['brand'] ?? ''), 0, 64),
					'category'   => mb_substr((string)($item['category'] ?? ''), 0, 64),
					'price'      => round((float)($item['price'] ?? 0), 2),
					'quantity'   => (int)($item['quantity'] ?? 1)
				];
			}

			$data = ['event' => $event['event'], 'id' => $event['id'], 'term' => mb_substr((string)($event['term'] ?? ''), 0, 100)];

			if ($items) {
				$data += ['value' => round((float)($event['value'] ?? 0), 2), 'currency' => substr((string)($event['currency'] ?? ''), 0, 3), 'items' => $items];
			}

			$user = [
				'ip'         => $ip,
				'user_agent' => html_entity_decode((string)($this->request->server['HTTP_USER_AGENT'] ?? ''), ENT_QUOTES, 'UTF-8'),
				'cookies'    => array_map(static fn ($value): string => html_entity_decode((string)$value, ENT_QUOTES, 'UTF-8'), array_filter($this->request->cookie, 'is_string'))
			];

			if ($this->customer->isLogged()) {
				$user += ['email' => $this->customer->getEmail(), 'telephone' => $this->customer->getTelephone(), 'firstname' => $this->customer->getFirstName(), 'lastname' => $this->customer->getLastName(), 'customer_id' => (int)$this->customer->getId()];
			}

			$client = new TiktokPixelClient((string)$this->config->get('analytics_tiktok_pixel_pixel'), html_entity_decode((string)$this->config->get('analytics_tiktok_pixel_token'), ENT_QUOTES, 'UTF-8'), (string)$this->config->get('analytics_tiktok_pixel_test'));

			$url = (string)parse_url((string)($event['url'] ?? ''), PHP_URL_HOST) === (string)parse_url((string)$this->config->get('config_url'), PHP_URL_HOST) ? (string)$event['url'] : (string)$this->config->get('config_url');

			$item_id = (string)$this->config->get('analytics_tiktok_pixel_item_id') ?: 'product_id';
			$log = $this->log;

			// After the answer, so the visitor does not wait
			fc_defer(static function () use ($client, $data, $user, $url, $item_id, $log): void {
				$error = $client->send($data, $user, $url, $item_id);

				if ($error !== '') {
					$log->write('TikTok Pixel: ' . $data['event'] . ': ' . $error);
				}
			});
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput('{}');
	}
}
