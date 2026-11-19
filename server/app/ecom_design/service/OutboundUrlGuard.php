<?php
namespace app\ecom_design\service;

use RuntimeException;

/**
 * Validates outbound endpoints and pins the verified DNS result. Callers may
 * accept HTTP by default for legacy customer deployments; callers may still
 * opt into HTTPS-only validation. Protocol support
 * never relaxes public-IP, credential, DNS-pinning or redirect boundaries.
 */
class OutboundUrlGuard
{
    private const MAX_URL_LENGTH = 2048;
    private const BLOCKED_IPV4_CIDRS = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8',
        '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24',
        '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    ];
    private const BLOCKED_IPV6_CIDRS = [
        '::/96', '::1/128', '::ffff:0:0/96', '64:ff9b::/96', '64:ff9b:1::/48',
        '100::/64', '2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20',
        '5f00::/16', 'fc00::/7', 'fe80::/10', 'ff00::/8',
    ];

    public static function inspect(string $url, string $label = 'AI 接口', bool $allowHttp = true): array
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > self::MAX_URL_LENGTH || str_contains($url, "\0")) {
            throw new RuntimeException($label . '地址无效');
        }

        $parts = parse_url($url);
        $scheme = is_array($parts) ? strtolower((string)($parts['scheme'] ?? '')) : '';
        $allowedSchemes = $allowHttp ? ['http', 'https'] : ['https'];
        if (!is_array($parts)
            || !in_array($scheme, $allowedSchemes, true)
            || trim((string)($parts['host'] ?? '')) === ''
            || isset($parts['user'])
            || isset($parts['pass'])) {
            throw new RuntimeException($label . '必须使用不含账号信息的 ' . ($allowHttp ? 'HTTP/HTTPS' : 'HTTPS') . ' 地址');
        }

        $rawHost = trim((string)$parts['host'], '[]');
        // cURL's CURLOPT_RESOLVE key must exactly match the URL host. A trailing
        // root-label dot would otherwise be stripped here while remaining in
        // the request URL, silently disabling the DNS pin.
        if (str_ends_with($rawHost, '.')) {
            throw new RuntimeException($label . '域名不能以点号结尾');
        }
        $host = strtolower($rawHost);
        $port = intval($parts['port'] ?? ($scheme === 'http' ? 80 : 443));
        $target = self::inspectHost($host, $port, $label);

        return $target + [
            'scheme' => $scheme,
            'resolve' => $target['host'] . ':' . $target['port'] . ':' . implode(',', array_map(
                static fn(string $ip): string => str_contains($ip, ':') ? '[' . $ip . ']' : $ip,
                $target['addresses']
            )),
        ];
    }

    public static function inspectHost(string $host, int $port, string $label = '出站连接'): array
    {
        $host = strtolower(rtrim(trim($host, '[]'), '.'));
        if ($host === ''
            || $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')) {
            throw new RuntimeException($label . '禁止访问本机或内网主机');
        }

        if ($port < 1 || $port > 65535) {
            throw new RuntimeException($label . '端口无效');
        }

        $addresses = self::resolve($host, $label);
        if (!$addresses) {
            throw new RuntimeException($label . '域名无法解析');
        }
        foreach ($addresses as $address) {
            if (!self::isPublicIp($address)) {
                throw new RuntimeException($label . '禁止访问私网、回环或保留地址');
            }
        }

        return [
            'host' => $host,
            'port' => $port,
            'addresses' => array_slice($addresses, 0, 8),
        ];
    }

    private static function resolve(string $host, string $label): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }
        if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw new RuntimeException($label . '域名格式无效');
        }

        $addresses = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                $address = trim((string)($record['ip'] ?? $record['ipv6'] ?? ''));
                if ($address !== '' && filter_var($address, FILTER_VALIDATE_IP)) {
                    $addresses[] = $address;
                }
            }
        }
        if (!$addresses) {
            foreach ((array)@gethostbynamel($host) as $address) {
                if (filter_var($address, FILTER_VALIDATE_IP)) {
                    $addresses[] = $address;
                }
            }
        }
        return array_values(array_unique($addresses));
    }

    private static function isPublicIp(string $address): bool
    {
        if (!filter_var($address, FILTER_VALIDATE_IP)) {
            return false;
        }
        $isIpv6 = str_contains($address, ':');
        if ($isIpv6 && !self::inCidr($address, '2000::/3')) {
            return false;
        }
        $cidrs = $isIpv6 ? self::BLOCKED_IPV6_CIDRS : self::BLOCKED_IPV4_CIDRS;
        foreach ($cidrs as $cidr) {
            if (self::inCidr($address, $cidr)) {
                return false;
            }
        }
        return true;
    }

    private static function inCidr(string $address, string $cidr): bool
    {
        [$network, $prefix] = explode('/', $cidr, 2);
        $addressBytes = @inet_pton($address);
        $networkBytes = @inet_pton($network);
        if ($addressBytes === false || $networkBytes === false || strlen($addressBytes) !== strlen($networkBytes)) {
            return false;
        }
        $prefixLength = intval($prefix);
        $totalBits = strlen($addressBytes) * 8;
        if ($prefixLength < 0 || $prefixLength > $totalBits) {
            return false;
        }
        $wholeBytes = intdiv($prefixLength, 8);
        if ($wholeBytes > 0 && substr($addressBytes, 0, $wholeBytes) !== substr($networkBytes, 0, $wholeBytes)) {
            return false;
        }
        $remainingBits = $prefixLength % 8;
        if ($remainingBits === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;
        return (ord($addressBytes[$wholeBytes]) & $mask) === (ord($networkBytes[$wholeBytes]) & $mask);
    }
}
