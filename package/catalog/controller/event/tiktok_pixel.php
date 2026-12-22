<?php
namespace Fcommerce\Catalog\Controller\Extension\TiktokPixel\Event;

use Fcommerce\System\Library\Extension\TiktokPixel\TiktokPixelClient;
use Fcommerce\System\Library\Tracking;

/**
 * Class TiktokPixel
 *
 * Sends the purchase from the server when an order gets its first status. This also counts customers who pay at the bank and
 * close the page before they come back.
 */
class TiktokPixel extends \Fcommerce\System\Engine\Controller {
	/**
	 * Trigger: catalog/model/checkout/order.addHistory/after
	 *
	 * @param string            $route
	 * @param array<int, mixed> $args
	 * @param mixed             $output
	 *
	 * @return void
	 */
	public function index(string &$route, array &$args, &$output): void {
		$order_id = (int)($args[0] ?? 0);

		if (!$order_id || !$this->config->get('analytics_tiktok_pixel_status') || !$this->config->get('analytics_tiktok_pixel_token')) {
			return;
		}

		$this->load->model('checkout/order');

		$order_info = $this->model_checkout_order->getOrder($order_id);

		// Not a sale: a failed payment and the like
		if (!$order_info || !$order_info['order_status_id'] || in_array((int)$order_info['order_status_id'], [7, 8, 10, 14, 16])) {
			return;
		}

		$tracking = new Tracking($this->registry);

		$cookies = $tracking->takeVisit($order_id, 'tiktok_pixel');

		if ($cookies === null) {
			return;
		}

		$event = $tracking->purchase($order_id);

		$type = $order_info['payment_city'] ? 'payment' : 'shipping';

		$text = static fn (mixed $value): string => html_entity_decode((string)$value, ENT_QUOTES, 'UTF-8');

		$user = [
			'ip'          => $order_info['forwarded_ip'] && filter_var($order_info['forwarded_ip'], FILTER_VALIDATE_IP) ? $order_info['forwarded_ip'] : $order_info['ip'],
			'user_agent'  => $text($order_info['user_agent']),
			'cookies'     => $cookies,
			'email'       => $text($order_info['email']),
			'telephone'   => $text($order_info['telephone']),
			'firstname'   => $text($order_info['firstname']),
			'lastname'    => $text($order_info['lastname']),
			'city'        => $text($order_info[$type . '_city']),
			'zone'        => $text($order_info[$type . '_zone_code']),
			'postcode'    => $text($order_info[$type . '_postcode']),
			'country'     => $text($order_info[$type . '_iso_code_2']),
			'customer_id' => (int)$order_info['customer_id']
		];

		$client = new TiktokPixelClient((string)$this->config->get('analytics_tiktok_pixel_pixel'), $text($this->config->get('analytics_tiktok_pixel_token')), (string)$this->config->get('analytics_tiktok_pixel_test'));

		$url = $this->url->link('checkout/success', 'language=' . $order_info['language_code'], true);
		$item_id = (string)$this->config->get('analytics_tiktok_pixel_item_id') ?: 'product_id';
		$log = $this->log;

		fc_defer(static function () use ($client, $event, $user, $url, $item_id, $log, $order_id): void {
			$error = $client->send($event, $user, $url, $item_id);

			if ($error !== '') {
				$log->write('TikTok Pixel: order ' . $order_id . ': ' . $error);
			}
		});
	}
}
