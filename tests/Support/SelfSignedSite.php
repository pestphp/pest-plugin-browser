<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Pest\Browser\Support\Port;
use RuntimeException;
use Symfony\Component\Process\Process;

final class SelfSignedSite
{
    /**
     * Run a test against a local HTTPS origin whose certificate no browser trusts.
     *
     * @param  Closure(string): void  $callback
     */
    public static function run(Closure $callback): void
    {
        $pem = self::certificate();
        $address = '127.0.0.1:'.Port::find();
        $process = new Process([PHP_BINARY, __DIR__.'/../Fixtures/https-site/server.php', $address, $pem]);
        $process->setTimeout(30);

        try {
            $process->start();

            if (! $process->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'Listening'))) {
                throw new RuntimeException('Could not start the HTTPS fixture server: '.$process->getErrorOutput());
            }

            $callback('https://'.$address);
        } finally {
            $process->stop();
            @unlink($pem);
        }
    }

    /**
     * Creates a throwaway self-signed certificate and key, returning the PEM file path.
     */
    private static function certificate(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $request = $key === false ? false : openssl_csr_new(['commonName' => '127.0.0.1'], $key);
        $certificate = $request === false || $request === true ? false : openssl_csr_sign($request, null, $key, 1);

        if ($key === false || $certificate === false
            || ! openssl_x509_export($certificate, $certificatePem)
            || ! openssl_pkey_export($key, $keyPem)) {
            throw new RuntimeException('Could not create a self-signed certificate: '.openssl_error_string());
        }

        $path = tempnam(sys_get_temp_dir(), 'pest-https-');
        file_put_contents($path, $certificatePem.$keyPem);

        return $path;
    }
}
