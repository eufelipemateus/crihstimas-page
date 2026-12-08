<?php

namespace App\Services\Christmas;

use RuntimeException;

final class SnapshotSigner
{
    public const DOMAIN = "livepix/christmas/snapshot/v1\n";

    private function seed(): string
    {
        if (! function_exists('sodium_crypto_sign_seed_keypair')) {
            throw new RuntimeException('Christmas signing requires PHP ext-sodium.');
        }

        $encoded = config('christmas.signing_seed');
        if (! is_string($encoded) || $encoded === '') {
            $path = config('christmas.signing_seed_file');
            $encoded = is_string($path) && is_readable($path) ? file_get_contents($path) : false;
        }
        $seed = is_string($encoded) ? base64_decode(trim($encoded), true) : false;
        if ($seed === false || strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            throw new RuntimeException('Christmas signing key missing or invalid. Run christmas:signing-key --generate.');
        }

        return $seed;
    }

    public function publicKey(): string
    {
        return base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($this->seed())));
    }

    public function envelope(array $snapshot): array
    {
        // Sign the exact UTF-8 bytes, not JSON reserialized by the browser.
        $payload = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $pair = sodium_crypto_sign_seed_keypair($this->seed());
        $secret = sodium_crypto_sign_secretkey($pair);
        try {
            $signature = sodium_crypto_sign_detached(self::DOMAIN.$payload, $secret);
        } finally {
            sodium_memzero($secret);
            sodium_memzero($pair);
        }

        return [
            'protocol' => 1,
            'payload' => base64_encode($payload),
            'signature' => base64_encode($signature),
        ];
    }
}
