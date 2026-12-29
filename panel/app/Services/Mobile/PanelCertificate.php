<?php

namespace App\Services\Mobile;

use App\Actions\Sites\ManageTls;

/**
 * The root certificate a phone needs to trust the panel: only when the
 * panel's certificate is from the server's own authority. The server sends
 * its own and the intermediate certificate, never the root, so the phone has
 * to get it whole beforehand (in the QR code).
 */
class PanelCertificate
{
    public function __construct(private readonly ManageTls $tls) {}

    /** DER; null for a panel with a public certificate (or without an own authority). */
    public function root(): ?string
    {
        // Not the sites' root: in a mirror they have the CA of one server on both.
        $ca = rescue(fn () => $this->tls->rootCa(), [], report: false);
        $pem = (string) ($ca['panel_pem'] ?? $ca['pem'] ?? '');
        if ($pem === '' || ! preg_match('/-----BEGIN CERTIFICATE-----(.+?)-----END CERTIFICATE-----/s', $pem, $m)) {
            return null;
        }
        $chain = $this->served();
        // Not reachable from here: the certificate does no harm, a phone without it would.
        if ($chain !== [] && ! collect($chain)->contains(fn ($cert) => openssl_x509_verify($cert, $pem) === 1)) {
            return null;
        }

        return base64_decode((string) preg_replace('/\s+/', '', $m[1]), true) ?: null;
    }

    /**
     * What the panel's address answers with, asked on this server.
     *
     * @return list<\OpenSSLCertificate>
     */
    protected function served(): array
    {
        $host = (string) parse_url((string) config('app.url'), PHP_URL_HOST);
        $context = stream_context_create(['ssl' => ['capture_peer_cert_chain' => true, 'verify_peer' => false, 'verify_peer_name' => false,
            'SNI_enabled' => true, 'peer_name' => $host]]);
        $conn = @stream_socket_client('ssl://127.0.0.1:'.(int) config('panel.port', 443), $errno, $errstr, 3, STREAM_CLIENT_CONNECT, $context);
        if ($conn === false) {
            return [];
        }
        $chain = stream_context_get_params($conn)['options']['ssl']['peer_certificate_chain'] ?? [];
        fclose($conn);

        return array_values($chain);
    }
}
