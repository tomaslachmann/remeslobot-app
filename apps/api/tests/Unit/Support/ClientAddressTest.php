<?php

use App\Support\Network\ClientAddress;

it('klíč klienta je IPv4 celá, IPv6 síť /64 a IPv4 mapovaná v IPv6 její IPv4', function (?string $ip, string $key) {
    expect(ClientAddress::key($ip))->toBe($key);
})->with([
    'IPv4' => ['192.0.2.7', '192.0.2.7'],
    'IPv4 mapovaná' => ['::ffff:1.2.3.4', '1.2.3.4'],
    'jiná IPv4 mapovaná' => ['::ffff:5.6.7.8', '5.6.7.8'],
    'IPv6' => ['2001:db8::1', '2001:db8::/64'],
    'IPv6 ze stejné /64' => ['2001:db8::ffff:1', '2001:db8::/64'],
    'loopback IPv6' => ['::1', '::/64'],
    'chybí' => [null, 'unknown'],
    'nesmysl' => ['abc', 'unknown'],
]);
