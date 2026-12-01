<?php

namespace App\Service;

use App\Entity\AppLicense;
use App\Entity\SchoolLicensePayment;
use App\Repository\AppLicenseRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Système de licence d'INSTALLATION signée (Ed25519).
 *
 * Une seule clé active couvre toute l'application sur une machine
 * (toutes les écoles hébergées) : expirée ou incohérente → tout se bloque.
 *
 *  - Le serveur ne connaît QUE la clé publique (APP_LICENSE_PUBLIC_KEY) :
 *    il vérifie mais ne peut pas forger.
 *  - La clé privée vit uniquement chez le superadmin réel (fichier,
 *    optionnellement chiffré par passphrase).
 *  - Le payload signé est lié à l'identifiant d'installation
 *    (APP_INSTALL_ID) : une clé émise pour une machine ne vaut pas sur
 *    une autre, et éditer la base (durée, illimité, dates) casse la
 *    signature et bloque l'installation.
 */
class LicenseManager
{
    private ?string $publicKeyRaw = null;
    private bool $publicKeyValid = false;

    public function __construct(
        private string $publicKeyB64,
        private string $installId,
        private LicenseCrypto $crypto,
    ) {
        $this->installId = trim($installId);
        $key = base64_decode(trim($publicKeyB64), true);
        if (is_string($key) && strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            $this->publicKeyRaw   = $key;
            $this->publicKeyValid = true;
        }
    }

    public function isConfigured(): bool
    {
        return $this->publicKeyValid && $this->installId !== '';
    }

    public function getInstallId(): string
    {
        return $this->installId;
    }

    // ── Vérification (à chaque requête) ─────────────────────────────────────

    /**
     * Vérifie la licence d'installation. Lève une RuntimeException si la
     * licence est expirée, incohérente, compromise, destinée à une autre
     * installation, ou si l'horloge de la machine hôte a été reculée
     * (fraude). Met à jour lastCheckedAt (persisté par l'appelant).
     */
    public function checkLicense(AppLicense $license): void
    {
        $now = new DateTimeImmutable();

        // Anti-fraude : retour arrière de l'horloge de la machine hôte.
        $lastCheck = $license->getLastCheckedAt();
        if ($lastCheck && $now < DateTimeImmutable::createFromMutable($lastCheck)) {
            throw new \RuntimeException('Date système modifiée. Veuillez remettre la date correcte.');
        }

        if (!$license->isEnabled()) {
            throw new \RuntimeException('Cette licence a été désactivée.');
        }

        if (!$this->publicKeyValid) {
            throw new \RuntimeException(
                'Clé publique de licence absente sur ce serveur (APP_LICENSE_PUBLIC_KEY). Contactez l\'éditeur.'
            );
        }
        if ($this->installId === '') {
            throw new \RuntimeException(
                'Cette installation n\'a pas d\'identifiant (APP_INSTALL_ID). Contactez l\'éditeur.'
            );
        }

        $payload   = $license->getPayload();
        $signature = $license->getSignature();
        if ($payload === null || $signature === null) {
            throw new \RuntimeException(
                'Cette licence n\'est pas signée (ancien format). Une clé d\'activation est requise.'
            );
        }

        if (!$this->crypto->verify($payload, $signature, $this->publicKeyB64)) {
            throw new \RuntimeException('Intégrité de la licence compromise. Une clé d\'activation est requise.');
        }

        try {
            $data = LicenseCrypto::parsePayload($payload);
        } catch (\InvalidArgumentException $e) {
            throw new \RuntimeException('Licence incohérente : ' . $e->getMessage());
        }

        if (!hash_equals($data['install_id'], $this->installId)) {
            throw new \RuntimeException('Cette licence est émise pour une autre installation.');
        }

        $validFrom = $data['valid_from'];
        if ($now < $validFrom) {
            throw new \RuntimeException('Cette licence n\'est pas encore valide.');
        }

        if (!$data['unlimited']) {
            $end = $validFrom->modify('+' . $data['duration_days'] . ' days');
            if ($now > $end) {
                throw new \RuntimeException('Licence expirée. Une clé d\'activation est requise pour renouveler.');
            }
        }

        $license->setLastCheckedAt(\DateTime::createFromImmutable($now));
    }

    // ── Émission (signature avec la clé privée) ─────────────────────────────

    /**
     * Signe un nouveau document de licence pour CETTE installation avec une
     * clé privée (seed base64 ou fichier JSON de license:keygen, chiffré ou
     * non). Ne persiste rien : le document peut être écrit dans un fichier
     * (machine tierce) ou appliqué via applyDocument().
     *
     * @return array{payload: string, signature: string}
     */
    public function issueDocument(
        string $secretKey,
        ?string $passphrase = null,
        int $durationDays = 30,
        bool $unlimited = false,
        string $type = 'pro',
        ?\DateTimeInterface $validFrom = null
    ): array {
        $seed = $this->crypto->extractSeed($secretKey, $passphrase);
        $payload = $this->crypto->createPayload(
            $this->installId,
            $validFrom ?? new \DateTime(),
            $unlimited ? 0 : $durationDays,
            $unlimited,
            $type
        );
        $signature = $this->crypto->sign($payload, $seed);

        return ['payload' => $payload, 'signature' => $signature];
    }

    // ── Application (vérification clé publique + persistance) ───────────────

    /**
     * Vérifie un document (payload + signature) contre la clé publique du
     * serveur puis le met en place comme licence d'installation unique.
     */
    public function applyDocument(array $document, EntityManagerInterface $em): AppLicense
    {
        $payload   = $document['payload'] ?? null;
        $signature = $document['signature'] ?? null;
        if (!is_string($payload) || !is_string($signature)) {
            throw new \InvalidArgumentException('Document de licence incomplet.');
        }

        if (!$this->publicKeyValid) {
            throw new \RuntimeException(
                'Clé publique de licence absente sur ce serveur (APP_LICENSE_PUBLIC_KEY).'
            );
        }

        if (!$this->crypto->verify($payload, $signature, $this->publicKeyB64)) {
            throw new \RuntimeException(
                'Licence refusée : signature invalide ou clé privée différente de la clé publique du serveur.'
            );
        }

        try {
            $data = LicenseCrypto::parsePayload($payload);
        } catch (\InvalidArgumentException $e) {
            throw new \RuntimeException('Licence refusée : ' . $e->getMessage());
        }

        if (!hash_equals($data['install_id'], $this->installId)) {
            throw new \RuntimeException(sprintf(
                'Cette licence est émise pour l\'installation « %s », pas pour celle-ci (« %s »).',
                $data['install_id'],
                $this->installId
            ));
        }

        /** @var AppLicenseRepository $repo */
        $repo    = $em->getRepository(AppLicense::class);
        $license = $repo->findInstallationLicense();

        if (!$license) {
            $license = new AppLicense();
            $license->setSchool(null);
            $license->setEnabled(true);
        }

        $license->setPayload($payload);
        $license->setSignature($signature);
        $license->setLicenceStartAt(\DateTime::createFromImmutable($data['valid_from']));
        $license->setLicenceDuration($data['duration_days']);
        $license->setLicenseType($data['type']);
        $license->setLicenseHash(hash('sha256', $payload)); // champ hérité, à titre d'empreinte
        $license->setLastCheckedAt(new \DateTime());

        $em->persist($license);
        $em->flush();

        return $license;
    }

    // ── Informations d'affichage ────────────────────────────────────────────

    /**
     * État complet d'une licence, calculé depuis le payload signé.
     * @return array{valid: bool, unlimited: bool, expired: bool, unsigned: bool, compromised: bool,
     *               type: string, start: ?DateTimeImmutable, end: ?DateTimeImmutable, remainingDays: ?int}
     */
    public function getLicenseInfo(AppLicense $license): array
    {
        $info = [
            'valid'         => false,
            'unlimited'     => false,
            'expired'       => false,
            'unsigned'      => false,
            'compromised'   => false,
            'type'          => $license->getLicenseType(),
            'start'         => null,
            'end'           => null,
            'remainingDays' => null,
        ];

        $payload   = $license->getPayload();
        $signature = $license->getSignature();
        $now       = new DateTimeImmutable();

        if ($payload === null || $signature === null) {
            $info['unsigned'] = true;
            return $info;
        }

        if (!$this->crypto->verify($payload, $signature, $this->publicKeyB64)) {
            $info['compromised'] = true;
            return $info;
        }

        $data = $license->getPayloadData();
        if ($data === null) {
            $info['compromised'] = true;
            return $info;
        }

        $info['type']      = $data['type'];
        $info['start']     = $data['valid_from'];
        $info['unlimited'] = $data['unlimited'];

        if (!$data['unlimited']) {
            $end = $data['valid_from']->modify('+' . $data['duration_days'] . ' days');
            $info['end']           = $end;
            $info['expired']       = $now > $end;
            $info['remainingDays'] = $now > $end ? 0 : (int) $now->diff($end)->days;
        }

        $info['valid'] = $license->isEnabled() && !$info['expired'] && $now >= $data['valid_from'];
        return $info;
    }

    /** Indique si la licence est expirée (payload d'abord, sinon colonnes héritées). */
    public function isExpired(AppLicense $license): bool
    {
        $data = $license->getPayloadData();
        if ($data !== null) {
            if ($data['unlimited']) {
                return false;
            }
            $end = $data['valid_from']->modify('+' . $data['duration_days'] . ' days');
            return new DateTimeImmutable() > $end;
        }
        $end = $this->getEndDate($license);
        return $end === null || new DateTimeImmutable() > $end;
    }

    /** Date d'expiration (null si illimitée), calculée du payload si présent. */
    public function getEndDate(AppLicense $license): ?DateTimeImmutable
    {
        $data = $license->getPayloadData();
        if ($data !== null) {
            if ($data['unlimited']) {
                return null;
            }
            return $data['valid_from']->modify('+' . $data['duration_days'] . ' days');
        }
        $start    = $license->getLicenceStartAt();
        $duration = $license->getLicenceDuration();
        if (!$start || !$duration) {
            return null;
        }
        return (new DateTimeImmutable($start->format('Y-m-d H:i:s')))->modify("+{$duration} days");
    }

    /** Jours restants (0 si expiré, null si illimité), calculés du payload si présent. */
    public function getRemainingDays(AppLicense $license): ?int
    {
        $end = $this->getEndDate($license);
        if ($end === null) {
            return null;
        }
        $now = new DateTimeImmutable();
        return $now >= $end ? 0 : (int) $now->diff($end)->days;
    }

    // ── Paiements ───────────────────────────────────────────────────────────

    /**
     * Enregistre un paiement pour la licence.
     * @param string $paymentMethod 'cash' | 'mobile_money' | 'bank_transfer'
     */
    public function recordPayment(
        AppLicense $license,
        int $amount,
        string $paymentMethod,
        EntityManagerInterface $em,
        ?\DateTimeInterface $date = null
    ): SchoolLicensePayment {
        $payment = new SchoolLicensePayment();
        $payment->setLicense($license);
        $payment->setPaymentAmount($amount);
        $payment->setPaymentMethod($paymentMethod);
        $payment->setDatePayment($date ?? new \DateTime());

        $em->persist($payment);
        $em->flush();

        return $payment;
    }
}
