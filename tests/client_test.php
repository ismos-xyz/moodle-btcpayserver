<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace paygw_btcpay;

#[\PHPUnit\Framework\Attributes\CoversClass(client::class)]
/**
 * Tests the BTCPay API client against a local HTTPS server.
 *
 * @package    paygw_btcpay
 * @copyright  2026 Libreria de Satoshi
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \paygw_btcpay\client
 */
final class client_test extends \advanced_testcase {
    /** @var resource|null Server process */
    private $server = null;

    /** @var string Directory with the certificate and the request log */
    private $dir;

    /** @var string|null CA bundle that existed before the test */
    private $previousca = null;

    /** @var string Base URL of the server */
    private $baseurl;

    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        $ca = $CFG->dataroot . '/moodleorgca.crt';
        $this->previousca = is_readable($ca) ? file_get_contents($ca) : null;
        @unlink($ca);
        // Moodle blocks requests to the local host by default.
        set_config('curlsecurityblockedhosts', '');
        set_config('curlsecurityallowedport', '');
        $this->dir = make_request_directory();
        $this->start_server();
    }

    protected function tearDown(): void {
        global $CFG;
        if ($this->server) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
        @unlink($CFG->dataroot . '/moodleorgca.crt');
        if ($this->previousca !== null) {
            file_put_contents($CFG->dataroot . '/moodleorgca.crt', $this->previousca);
        }
        parent::tearDown();
    }

    /**
     * An untrusted certificate must stop the request before the API key is sent.
     */
    public function test_untrusted_certificate_is_rejected(): void {
        $client = new client($this->baseurl, 'secret-key', 'store');
        $calls = [
            fn() => $client->get_invoice('test-invoice'),
            fn() => $client->create_invoice(10, 'EUR'),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('An untrusted certificate must be rejected.');
            } catch (\moodle_exception $e) {
                $this->assertStringContainsStringIgnoringCase('certificate', $e->debuginfo);
            }
        }
        $this->assertSame('', $this->received());
    }

    /**
     * The same server must work once its certificate is trusted.
     */
    public function test_trusted_certificate_is_accepted(): void {
        global $CFG;
        copy($this->dir . '/cert.pem', $CFG->dataroot . '/moodleorgca.crt');
        $client = new client($this->baseurl, 'secret-key', 'store');
        $this->assertSame('test-invoice', $client->get_invoice('test-invoice')['id']);
        $this->assertStringContainsString('Authorization: token secret-key', $this->received());
    }

    /**
     * A trusted certificate issued for another host must be rejected.
     */
    public function test_certificate_for_another_host_is_rejected(): void {
        global $CFG;
        copy($this->dir . '/cert.pem', $CFG->dataroot . '/moodleorgca.crt');
        $client = new client(str_replace('localhost', '127.0.0.1', $this->baseurl), 'secret-key', 'store');
        try {
            $client->get_invoice('test-invoice');
            $this->fail('A certificate for another host must be rejected.');
        } catch (\moodle_exception $e) {
            $this->assertMatchesRegularExpression('/certificate|subject name/i', $e->debuginfo);
            $this->assertSame('', $this->received());
        }
    }

    /**
     * A redirect must fail without sending the API key to the new address.
     */
    public function test_redirect_is_not_followed(): void {
        global $CFG;
        copy($this->dir . '/cert.pem', $CFG->dataroot . '/moodleorgca.crt');
        $client = new client($this->baseurl, 'secret-key', 'redirect');
        try {
            $client->get_invoice('test-invoice');
            $this->fail('A redirect must not be followed.');
        } catch (\moodle_exception $e) {
            $this->assertStringContainsString('/stores/redirect/', $this->received());
            $this->assertStringNotContainsString('/final', $this->received());
            $this->assertStringContainsString('redirects are not followed', (string) $e->debuginfo);
        }
    }

    /**
     * Requests decrypted by the server.
     *
     * @return string
     */
    private function received(): string {
        return (string) file_get_contents($this->dir . '/requests.log');
    }

    /**
     * Start an HTTPS server with a self-signed certificate for localhost.
     */
    private function start_server(): void {
        file_put_contents($this->dir . '/openssl.cnf', implode("\n", [
            '[req]', 'distinguished_name = dn', '[dn]',
            '[ext]', 'subjectAltName = DNS:localhost', 'basicConstraints = critical,CA:TRUE',
        ]));
        $options = [
            'config' => $this->dir . '/openssl.cnf', 'x509_extensions' => 'ext', 'digest_alg' => 'sha256',
            'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];
        $key = openssl_pkey_new($options);
        $csr = openssl_csr_new(['commonName' => 'localhost'], $key, $options);
        openssl_x509_export(openssl_csr_sign($csr, null, $key, 1, $options), $cert);
        openssl_pkey_export($key, $keypem, null, $options);
        file_put_contents($this->dir . '/cert.pem', $cert);
        file_put_contents($this->dir . '/server.pem', $cert . $keypem);
        file_put_contents($this->dir . '/requests.log', '');
        file_put_contents($this->dir . '/server.php', <<<'EOF'
<?php
$context = stream_context_create(['ssl' => ['local_cert' => __DIR__ . '/server.pem']]);
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
echo stream_socket_get_name($server, false), "\n";
$end = time() + 120;
while (time() < $end) {
    $client = @stream_socket_accept($server, 10);
    if (!$client) {
        continue;
    }
    stream_set_timeout($client, 5);
    if (@stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
        $request = '';
        while (($line = fgets($client)) !== false && trim($line) !== '') {
            $request .= $line;
        }
        if ($request !== '') {
            file_put_contents(__DIR__ . '/requests.log', $request, FILE_APPEND);
            $body = '{"id":"test-invoice","checkoutLink":"https://localhost/i/test-invoice"}';
            $redirect = strpos($request, '/stores/redirect/') !== false;
            fwrite($client, ($redirect ? "HTTP/1.1 302 Found\r\nLocation: /final" : 'HTTP/1.1 200 OK') .
                "\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) .
                "\r\nConnection: close\r\n\r\n" . $body);
        }
    }
    fclose($client);
}
EOF);
        $this->server = proc_open(
            [PHP_BINARY, $this->dir . '/server.php'],
            [1 => ['pipe', 'w'], 2 => ['file', $this->dir . '/server.err', 'w']],
            $pipes
        );
        $address = trim((string) fgets($pipes[1]));
        $this->assertNotSame('', $address, 'The HTTPS server did not start.');
        $this->baseurl = 'https://localhost:' . substr($address, strrpos($address, ':') + 1);
    }
}
