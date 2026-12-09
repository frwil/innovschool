<?php

namespace App\Entity;

use App\Repository\SchoolPeriodSettingsRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Réglages annuels d'un établissement (école × période scolaire).
 * Aujourd'hui : la note de passage des bulletins, définie par un superadmin.
 * Sert de valeur par défaut pour toutes les classes de l'école sur l'année,
 * sauf override au niveau de la classe (SchoolClassPeriod::$passingNote).
 * null (ou ligne absente) = non défini : l'impression des bulletins l'exige.
 */
#[ORM\Entity(repositoryClass: SchoolPeriodSettingsRepository::class)]
#[ORM\Table(name: 'school_period_settings')]
#[ORM\UniqueConstraint(name: 'uniq_school_period_settings', columns: ['school_id', 'period_id'])]
class SchoolPeriodSettings
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: School::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?School $school = null;

    #[ORM\ManyToOne(targetEntity: SchoolPeriod::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?SchoolPeriod $period = null;

    /** Note de passage des bulletins (10-14) ; null = non définie. */
    #[ORM\Column(nullable: true)]
    private ?int $passingNote = null;

    public function getId(): ?int
    {
        return $this->id;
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

    public function getPeriod(): ?SchoolPeriod
    {
        return $this->period;
    }

    public function setPeriod(?SchoolPeriod $period): self
    {
        $this->period = $period;

        return $this;
    }

    public function getPassingNote(): ?int
    {
        return $this->passingNote;
    }

    public function setPassingNote(?int $passingNote): self
    {
        $this->passingNote = $passingNote;

        return $this;
    }
}
