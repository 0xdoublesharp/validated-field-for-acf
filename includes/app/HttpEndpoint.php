<?php
namespace ACF_VF\App;
defined('ABSPATH') || exit;
/** Shared configuration safety, without external delivery. */
final class HttpEndpoint {
    /** Check the address as written, for configuration and queueing. Delivery must use validate_endpoint(). */
    public static function validate_url(string $url) {
        $parts = wp_parse_url($url); $host = strtolower($parts['host'] ?? '');
        $address = (bool) filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
        $name = strlen($host) <= 253 && preg_match('/^(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $host);
        if (!$parts || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url) || strtolower($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) || (isset($parts['port']) && (int) $parts['port'] !== 443) || (!$address && !$name && $host !== 'localhost')) { return new \WP_Error('webhook_endpoint', 'Webhook requires a public HTTPS URL on port 443.'); }
        if ($host === 'localhost' || substr($host, -6) === '.local' || substr($host, -9) === '.internal' || ($address && !self::addresses($host))) { return new \WP_Error('webhook_endpoint', 'Private webhook addresses are prohibited.'); }
        return $url;
    }

    /** Check the address and every host address it resolves to now. */
    public static function validate_endpoint(string $url) {
        $valid = self::validate_url($url);
        if (is_wp_error($valid)) { return $valid; }
        if (!wp_http_validate_url($url)) { return new \WP_Error('webhook_endpoint', 'Webhook requires a public HTTPS URL on port 443.'); }
        if (!self::addresses(strtolower((string) wp_parse_url($url, PHP_URL_HOST)))) { return new \WP_Error('webhook_endpoint', 'Webhook hostname has no public address.'); }
        return $url;
    }

    public static function addresses(string $host): array {
        if (filter_var($host, FILTER_VALIDATE_IP)) { $addresses = [$host]; }
        else {
            $addresses = gethostbynamel($host) ?: [];
            if (function_exists('dns_get_record')) {
                foreach ((array) @dns_get_record($host, DNS_AAAA) as $record) { if (!empty($record['ipv6'])) { $addresses[] = $record['ipv6']; } }
            }
        }
        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (defined('FILTER_FLAG_GLOBAL_RANGE')) { $flags |= FILTER_FLAG_GLOBAL_RANGE; }
        foreach ($addresses as $address) {
            if (!filter_var($address, FILTER_VALIDATE_IP, $flags)) { return []; }
        }
        return array_values(array_unique($addresses));
    }

}
