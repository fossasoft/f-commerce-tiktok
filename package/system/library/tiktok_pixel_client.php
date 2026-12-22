<?php
namespace Fcommerce\System\Library\Extension\TiktokPixel;
/**
 * Class TiktokPixelClient
 *
 * Sends events to the Events API of TikTok. It knows nothing about the shop.
 */
class TiktokPixelClient {
	private const URL = 'https://business-api.tiktok.com/open_api/v1.3/event/track/';

	// The pixel counts page views by itself
	public const NAMES = [
		'view_item'        => 'ViewContent',
		'search'           => 'Search',
		'add_to_cart'      => 'AddToCart',
		'add_to_wishlist'  => 'AddToWishlist',
		'begin_checkout'   => 'InitiateCheckout',
		'add_payment_info' => 'AddPaymentInfo',
		'purchase'         => 'Purchase',
		'sign_up'          => 'CompleteRegistration',
		'contact'          => 'Contact'
	];

	/**
	 * @param string $pixel
	 * @param string $token
	 * @param string $test
	 */
	public function __construct(private string $pixel, #[\SensitiveParameter] private string $token, private string $test = '') {
	}

	/**
	 * @param array<string, mixed> $event   from the Tracking library
	 * @param array<string, mixed> $user    ip, user_agent, cookies, and what is known of the customer
	 * @param string               $url     the page
	 * @param string               $item_id product_id or model
	 *
	 * @return string an error, or an empty string
	 */
	public function send(array $event, array $user, string $url, string $item_id): string {
		if (!isset(self::NAMES[$event['event']])) {
			return '';
		}

		$body = ['event_source' => 'web', 'event_source_id' => $this->pixel, 'data' => [$this->build($event, $user, $url, $item_id)]];

		if ($this->test !== '') {
			$body['test_event_code'] = $this->test;
		}

		[$status, $answer, $error] = self::post(defined('TIKTOK_PIXEL_URL') ? (string)constant('TIKTOK_PIXEL_URL') : self::URL, ['Access-Token: ' . $this->token], $body);

		if ($error !== '') {
			return $error;
		}

		// TikTok answers 200 also when it refuses
		return $status == 200 && (string)($answer['code'] ?? '') === '0' ? '' : 'HTTP ' . $status . ' ' . ($answer['message'] ?? '');
	}

	/**
	 * @param array<string, mixed> $event
	 * @param array<string, mixed> $user
	 * @param string               $url
	 * @param string               $item_id
	 *
	 * @return array<string, mixed>
	 */
	private function build(array $event, array $user, string $url, string $item_id): array {
		$phone = self::phone((string)($user['telephone'] ?? ''), strtoupper((string)($user['country'] ?? '')));

		$data = [
			'email'       => self::hash(strtolower(trim((string)($user['email'] ?? '')))),
			'phone'       => $phone !== '' ? self::hash('+' . $phone) : '',
			'external_id' => !empty($user['customer_id']) ? self::hash((string)$user['customer_id']) : '',
			'ip'          => (string)($user['ip'] ?? ''),
			'user_agent'  => (string)($user['user_agent'] ?? ''),
			'ttp'         => (string)($user['cookies']['_ttp'] ?? ''),
			'ttclid'      => (string)($user['cookies']['ttclid'] ?? '')
		];

		$properties = [];

		if (!empty($event['items'])) {
			$properties = [
				'content_type' => 'product',
				'value'        => $event['value'],
				'currency'     => $event['currency'],
				'contents'     => array_map(static fn (array $item): array => ['content_id' => (string)($item[$item_id] ?: $item['product_id']), 'content_name' => $item['name'], 'content_category' => $item['category'], 'brand' => $item['brand'], 'quantity' => $item['quantity'], 'price' => $item['price']], $event['items'])
			];
		}

		if (!empty($event['term'])) {
			$properties['query'] = $event['term'];
		}

		if (!empty($event['order_id'])) {
			$properties['order_id'] = (string)$event['order_id'];
		}

		$result = [
			'event'      => self::NAMES[$event['event']],
			'event_time' => time(),
			'event_id'   => $event['id'],
			'user'       => array_filter($data, static fn (string $value): bool => $value !== ''),
			'page'       => ['url' => $url]
		];

		return $properties ? $result + ['properties' => $properties] : $result;
	}

	/**
	 * @param string $value
	 *
	 * @return string
	 */
	private static function hash(string $value): string {
		return $value === '' ? '' : hash('sha256', $value);
	}

	/**
	 * A telephone with its country code, digits only. Greek and Cypriot ones often come without it.
	 *
	 * @param string $phone
	 * @param string $country
	 *
	 * @return string
	 */
	private static function phone(string $phone, string $country): string {
		$plus = str_starts_with(trim($phone), '+');
		$digits = (string)preg_replace('/\D/', '', $phone);

		if (str_starts_with($digits, '00')) {
			return substr($digits, 2);
		}

		if (!$plus && strlen($digits) == 10 && preg_match('/^(69|2)/', $digits) && in_array($country, ['', 'GR'])) {
			return '30' . $digits;
		}

		if (!$plus && strlen($digits) == 8 && $country == 'CY') {
			return '357' . $digits;
		}

		return $digits;
	}

	/**
	 * @param string               $url
	 * @param array<int, string>   $headers
	 * @param array<string, mixed> $body
	 *
	 * @return array{0: int, 1: array<string, mixed>, 2: string} status, answer, connection error
	 */
	private static function post(string $url, array $headers, array $body): array {
		$curl = curl_init($url);

		curl_setopt_array($curl, [
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
			CURLOPT_HTTPHEADER     => array_merge(['Content-Type: application/json'], $headers),
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => 5,
			CURLOPT_TIMEOUT        => 15
		]);

		$answer = curl_exec($curl);

		return [(int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), (array)json_decode((string)$answer, true), $answer === false ? curl_error($curl) : ''];
	}
}
