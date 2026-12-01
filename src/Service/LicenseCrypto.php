<?php

namespace App\Service;

/**
 * Couche cryptographique du système de licences.
 *
 * Schéma : signatures Ed25519 (ext-sodium, incluse dans PHP >= 7.2).
 *  - La clé privée (seed 32 octets) vit UNIQUEMENT chez le superadmin réel
 *    (fichier, optionnellement chiffré par passphrase Argon2id).
 *  - Le serveur ne connaît que la clé publique : il peut VÉRIFIER une
 *    licence mais pas en FORGER une.
 *  - La licence est un document JSON signé : éditer la base (durée, mode
 *    illimité, dates) casse la vérification de signature.
 */
class LicenseCrypto
{
    public const DOCUMENT_FORMAT = 'innovskool-license';
    public const DOCUMENT_VERSION = 1;

    public function __construct()
    {
        if (!function_exists('sodium_crypto_sign_detached')) {
            throw new \RuntimeException(
                "L'extension PHP sodium est requise pour le système de licences (inclus par défaut dans PHP >= 7.2)."
            );
        }
    }

    // ── Clés ────────────────────────────────────────────────────────────────

    /** @return array{seed: string, public: string} base64 des clés seed (32 o) et publique (32 o) */
    public function generateKeypair(): array
    {
        $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
        $kp   = sodium_crypto_sign_seed_keypair($seed);
        return [
            'seed'   => base64_encode($seed),
            'public' => base64_encode(sodium_crypto_sign_publickey($kp)),
        ];
    }

    /** Clé publique (base64) dérivée d'un seed (base64). */
    public function publicKeyFromSeed(string $seedB64): string
    {
        $seed = base64_decode($seedB64, true);
        if (!is_string($seed) || strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            throw new \InvalidArgumentException('Clé privée invalide (seed Ed25519 attendu, base64).');
        }
        $kp = sodium_crypto_sign_seed_keypair($seed);
        return base64_encode(sodium_crypto_sign_publickey($kp));
    }

    // ── Signature ───────────────────────────────────────────────────────────

    /** Signature détachée (base64) d'un message avec un seed (base64). */
    public function sign(string $message, string $seedB64): string
    {
        $seed = base64_decode($seedB64, true);
        if (!is_string($seed) || strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            throw new \InvalidArgumentException('Clé privée invalide (seed Ed25519 attendu, base64).');
        }
        $kp  = sodium_crypto_sign_seed_keypair($seed);
        $sig = sodium_crypto_sign_detached($message, sodium_crypto_sign_secretkey($kp));
        return base64_encode($sig);
    }

    /** Vérifie une signature (base64) avec la clé publique (base64). */
    public function verify(string $message, string $signatureB64, string $publicB64): bool
    {
        $sig = base64_decode($signatureB64, true);
        $pub = base64_decode($publicB64, true);
        if (!is_string($sig) || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }
        if (!is_string($pub) || strlen($pub) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return false;
        }
        try {
            return sodium_crypto_sign_verify_detached($sig, $message, $pub);
        } catch (\SodiumException) {
            return false;
        }
    }

    // ── Fichier de clé privée ───────────────────────────────────────────────

    /** Sérialise le seed en fichier JSON (optionnellement chiffré). */
    public function encodeSecretKeyFile(string $seedB64, ?string $passphrase = null): string
    {
        $doc = ['v' => 1, 'type' => 'innovskool-license-private-key', 'public' => $this->publicKeyFromSeed($seedB64)];
        if ($passphrase !== null && $passphrase !== '') {
            $salt  = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $key   = sodium_crypto_pwhash(
                SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
                $passphrase,
                $salt,
                SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
                SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
                SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13
            );
            $doc['kdf']   = 'argon2id13';
            $doc['ops']   = SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE;
            $doc['mem']   = SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE;
            $doc['salt']  = base64_encode($salt);
            $doc['nonce'] = base64_encode($nonce);
            $doc['box']   = base64_encode(sodium_crypto_secretbox(base64_decode($seedB64), $nonce, $key));
        } else {
            $doc['seed'] = $seedB64;
        }
        return json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Extrait le seed (base64) d'un contenu de fichier de clé privée
     * (JSON de license:keygen) — déchiffre si une passphrase est fournie.
     */
    public function extractSeed(string $fileContent, ?string $passphrase = null): string
    {
        $doc = json_decode(trim($fileContent), true);
        if (is_array($doc) && isset($doc['seed']) && is_string($doc['seed'])) {
            return $doc['seed'];
        }
        if (is_array($doc) && isset($doc['box'])) {
            if ($passphrase === null || $passphrase === '') {
                throw new \InvalidArgumentException('Cette clé privée est chiffrée : fournissez la passphrase.');
            }
            $salt  = base64_decode($doc['salt'] ?? '', true);
            $nonce = base64_decode($doc['nonce'] ?? '', true);
            $box   = base64_decode($doc['box'] ?? '', true);
            if (!is_string($salt) || !is_string($nonce) || !is_string($box)) {
                throw new \InvalidArgumentException('Fichier de clé privée chiffré illisible.');
            }
            $key = sodium_crypto_pwhash(
                SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
                $passphrase,
                $salt,
                (int) ($doc['ops'] ?? SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE),
                (int) ($doc['mem'] ?? SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE),
                SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13
            );
            $seed = sodium_crypto_secretbox_open($box, $nonce, $key);
            if (!is_string($seed)) {
                throw new \InvalidArgumentException('Passphrase incorrecte ou clé privée corrompue.');
            }
            return base64_encode($seed);
        }
        // Support d'un seed collé brut (base64 simple).
        $candidate = trim($fileContent);
        $raw       = base64_decode($candidate, true);
        if (is_string($raw) && strlen($raw) === SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            return $candidate;
        }
        throw new \InvalidArgumentException('Contenu de clé privée non reconnu.');
    }

    // ── Document de licence ─────────────────────────────────────────────────

    /**
     * Construit le payload canonique (JSON déterministe, ordre des champs fixé).
     * Toutes les propriétés de validité vivent DANS le payload signé :
     * le mode illimité est un booléen explicite, indépendant de la durée.
     * Le payload est lié à UNE installation (identifiant unique par machine).
     */
    public function createPayload(
        string $installId,
        \DateTimeInterface $validFrom,
        int $durationDays,
        bool $unlimited,
        string $type
    ): string {
        $installId = trim($installId);
        if ($installId === '' || strlen($installId) > 128) {
            throw new \InvalidArgumentException('Identifiant d\'installation requis (1 à 128 caractères).');
        }
        if (!in_array($type, ['trial', 'pro'], true)) {
            throw new \InvalidArgumentException('Type de licence invalide (trial ou pro).');
        }
        if (!$unlimited && $durationDays < 1) {
            throw new \InvalidArgumentException('La durée doit être d\'au moins 1 jour pour une licence limitée.');
        }

        $data = [
            'v'             => self::DOCUMENT_VERSION,
            'install_id'    => $installId,
            'valid_from'    => \DateTimeImmutable::createFromInterface($validFrom)->format('Y-m-d H:i:s'),
            'duration_days' => $unlimited ? 0 : $durationDays,
            'unlimited'     => $unlimited,
            'type'          => $type,
            'issued_at'     => (new \DateTimeImmutable())->format('Y-m-d\TH:i:s'),
            'nonce'         => bin2hex(random_bytes(8)),
        ];

        return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Parse et valide un payload signé.
     * @return array{valid_from: \DateTimeImmutable, duration_days: int, unlimited: bool, type: string, install_id: string}
     */
    public static function parsePayload(string $payloadJson): array
    {
        $data = json_decode($payloadJson, true);
        if (!is_array($data)) {
            throw new \InvalidArgumentException('Payload illisible.');
        }
        if (($data['v'] ?? null) !== self::DOCUMENT_VERSION) {
            throw new \InvalidArgumentException('Version de licence non supportée.');
        }
        $installId = trim((string) ($data['install_id'] ?? ''));
        if ($installId === '' || strlen($installId) > 128) {
            throw new \InvalidArgumentException('Payload sans installation valide.');
        }
        $unlimited = $data['unlimited'] ?? false;
        if (!is_bool($unlimited)) {
            throw new \InvalidArgumentException('Drapeau « illimité » invalide.');
        }
        $days = $data['duration_days'] ?? 0;
        if (!is_int($days) || $days < 0) {
            throw new \InvalidArgumentException('Durée invalide.');
        }
        if (!$unlimited && $days < 1) {
            throw new \InvalidArgumentException('Licence limitée sans durée valide.');
        }
        $type = $data['type'] ?? '';
        if (!in_array($type, ['trial', 'pro'], true)) {
            throw new \InvalidArgumentException('Type de licence invalide.');
        }
        $validFromStr = (string) ($data['valid_from'] ?? '');
        $validFrom = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $validFromStr);
        if (!$validFrom || $validFrom->format('Y-m-d H:i:s') !== $validFromStr) {
            throw new \InvalidArgumentException('Date de validité illisible.');
        }

        return [
            'install_id'    => $installId,
            'valid_from'    => $validFrom,
            'duration_days' => $unlimited ? 0 : $days,
            'unlimited'     => $unlimited,
            'type'          => $type,
        ];
    }

    /** Sérialise un document de licence (payload + signature) à écrire dans un fichier. */
    public function encodeDocument(string $payloadJson, string $signatureB64): string
    {
        return json_encode([
            'format'    => self::DOCUMENT_FORMAT,
            'v'         => self::DOCUMENT_VERSION,
            'payload'   => $payloadJson,
            'signature' => $signatureB64,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Parse un document de licence (fichier uploadé).
     * @return array{payload: string, signature: string}
     */
    public function parseDocument(string $content): array
    {
        $doc = json_decode(trim($content), true);
        if (!is_array($doc)
            || ($doc['format'] ?? null) !== self::DOCUMENT_FORMAT
            || !isset($doc['payload'], $doc['signature'])
            || !is_string($doc['payload']) || !is_string($doc['signature'])
        ) {
            throw new \InvalidArgumentException('Fichier de licence non reconnu.');
        }
        return ['payload' => $doc['payload'], 'signature' => $doc['signature']];
    }
}
