<?php

namespace App\Entity;

use App\Repository\AppLicenseRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: AppLicenseRepository::class)]
#[ORM\HasLifecycleCallbacks]
class AppLicense
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: "integer")]
    private ?int $id = null;

    #[ORM\Column(type: "datetime")]
    private \DateTimeInterface $licenceStartAt;

    #[ORM\Column(type: "integer", options: ["default" => 30])]
    private int $licenceDuration = 30;

    #[ORM\Column(type: "integer", options: ["default" => 0])]
    private int $licenceAmount = 0;

    #[ORM\Column(type: "string", length: 255)]
    private string $licenseHash;

    /**
     * Null pour la licence d'installation (une seule clé active couvre
     * toute l'application). Les lignes liées à une école sont héritées
     * de l'ancien modèle et ignorées par la vérification.
     */
    #[ORM\ManyToOne(targetEntity: School::class, inversedBy: 'licenses')]
    #[ORM\JoinColumn(nullable: true)]
    private ?School $school = null;

    #[ORM\Column(type: "boolean", options: ["default" => false])]
    private bool $enabled = false;

    #[ORM\Column(type: "datetime_immutable", options: ["default" => "CURRENT_TIMESTAMP"])]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(type: "datetime_immutable", nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    #[ORM\Column(type: "string", length: 20, options: ["default" => "trial"])]
    private string $licenseType = 'trial';

    /**
     * Document signé (JSON canonique) : source de vérité de la validité.
     * Les colonnes de dates/durée ci-dessus ne sont qu'un miroir d'affichage.
     */
    #[ORM\Column(type: "text", nullable: true)]
    private ?string $payload = null;

    /** Signature Ed25519 du payload (base64). */
    #[ORM\Column(type: "string", length: 255, nullable: true)]
    private ?string $signature = null;

    /** Dernière vérification réussie — détecte un retour arrière de l'horloge hôte. */
    #[ORM\Column(type: "datetime", nullable: true)]
    private ?\DateTimeInterface $lastCheckedAt = null;

    /** Cache du payload décodé (invalidé par setPayload). */
    private ?array $decodedPayload = null;

    #[ORM\PrePersist]
    public function onPrePersist(): void
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
    }

    #[ORM\PreUpdate]
    public function onPreUpdate(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    #[ORM\OneToMany(mappedBy: 'license', targetEntity: SchoolLicensePayment::class, cascade: ['persist', 'remove'])]
    private Collection $payments;

    public function __construct(
        ?\DateTimeInterface $licenceStartAt = null,
        int $licenceDuration = 30,
        int $licenceAmount = 0,
        ?School $school = null
    ) {
        $this->licenceStartAt = $licenceStartAt ?: new \DateTime();
        $this->licenceDuration = $licenceDuration;
        $this->licenceAmount = $licenceAmount;
        $this->licenseHash = hash('sha256', uniqid('LST', true));
        $this->school = $school;
        $this->payments = new ArrayCollection();
    }
    // Getters et setters

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLicenceStartAt(): \DateTimeInterface
    {
        return $this->licenceStartAt;
    }

    public function setLicenceStartAt(\DateTimeInterface $licenceStartAt): self
    {
        $this->licenceStartAt = $licenceStartAt;
        return $this;
    }

    public function getLicenceDuration(): int
    {
        return $this->licenceDuration;
    }

    public function setLicenceDuration(int $licenceDuration): self
    {
        $this->licenceDuration = $licenceDuration;
        return $this;
    }

    public function getLicenceAmount(): int
    {
        return $this->licenceAmount;
    }

    public function setLicenceAmount(int $licenceAmount): self
    {
        $this->licenceAmount = $licenceAmount;
        return $this;
    }

    public function getLicenseHash(): string
    {
        return $this->licenseHash;
    }

    public function setLicenseHash(string $licenseHash): self
    {
        $this->licenseHash = $licenseHash;
        return $this;
    }

    public function getSchool(): ?School
    {
        return $this->school;
    }

    public function setSchool(?School $school): self
    {
        $this->school = $school;
        return $this;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): self
    {
        $this->enabled = $enabled;
        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getPayments(): Collection
    {
        return $this->payments;
    }

    public function addPayment(SchoolLicensePayment $payment): self
    {
        if (!$this->payments->contains($payment)) {
            $this->payments[] = $payment;
            $payment->setLicense($this);
        }
        return $this;
    }

    public function removePayment(SchoolLicensePayment $payment): self
    {
        if ($this->payments->removeElement($payment)) {
            if ($payment->getLicense() === $this) {
                $payment->setLicense(null);
            }
        }
        return $this;
    }

    public function getPayload(): ?string
    {
        return $this->payload;
    }

    public function setPayload(?string $payload): self
    {
        $this->payload = $payload;
        $this->decodedPayload = null;
        return $this;
    }

    public function getSignature(): ?string
    {
        return $this->signature;
    }

    public function setSignature(?string $signature): self
    {
        $this->signature = $signature;
        return $this;
    }

    public function getLastCheckedAt(): ?\DateTimeInterface
    {
        return $this->lastCheckedAt;
    }

    public function setLastCheckedAt(?\DateTimeInterface $lastCheckedAt): self
    {
        $this->lastCheckedAt = $lastCheckedAt;
        return $this;
    }

    /**
     * Payload décodé (validé), ou null si la licence n'est pas signée.
     * Le décodage est mis en cache ; toute la validité est relue du payload.
     */
    public function getPayloadData(): ?array
    {
        if ($this->payload === null) {
            return null;
        }
        if ($this->decodedPayload === null) {
            try {
                $this->decodedPayload = \App\Service\LicenseCrypto::parsePayload($this->payload);
            } catch (\InvalidArgumentException) {
                $this->decodedPayload = false;
            }
        }
        return $this->decodedPayload ?: null;
    }

    /** Le mode illimité vit dans le payload signé, pas dans la durée en base. */
    public function isUnlimited(): bool
    {
        $data = $this->getPayloadData();
        return $data !== null && ($data['unlimited'] ?? false) === true;
    }

    public function isTrial(): bool
    {
        return $this->licenseType === 'trial';
    }

    public function getLicenseType(): string
    {
        return $this->licenseType;
    }

    public function setLicenseType(string $licenseType): self
    {
        $allowed = ['trial', 'pro'];
        if (!in_array($licenseType, $allowed, true)) {
            throw new \InvalidArgumentException("Type de licence invalide.");
        }
        $this->licenseType = $licenseType;
        return $this;
    }

    public function isPro(): bool
    {
        return $this->licenseType === 'pro';
    }

    public function licenseEndDate(): ?\DateTimeInterface
    {
        if ($this->licenceStartAt) {
            $start = $this->licenceStartAt instanceof \DateTimeInterface ? \DateTime::createFromFormat('Y-m-d H:i:s', $this->licenceStartAt->format('Y-m-d H:i:s')) : new \DateTime();
            return $start->modify("+{$this->licenceDuration} days");
        }
        return null;
    }
}
