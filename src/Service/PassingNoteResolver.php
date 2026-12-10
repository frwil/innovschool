<?php

namespace App\Service;

use App\Entity\School;
use App\Entity\SchoolClassPeriod;
use App\Entity\SchoolPeriod;
use App\Entity\SchoolPeriodSettings;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Résolution de la note de passage des bulletins :
 *   classe (SchoolClassPeriod::$passingNote)
 *   → école/année (SchoolPeriodSettings::$passingNote)
 *   → valeur par défaut (DEFAULT_PASSING_NOTE = 10) : les bulletins restent
 *     imprimables même sans configuration.
 *
 * La résolution part du SchoolClassPeriod lui-même (son école et sa période),
 * jamais du contexte de session : le worker asynchrone peut ainsi résoudre
 * sans session, et on ne mélange pas l'école courante avec celle de la classe.
 */
class PassingNoteResolver
{
    public const DEFAULT_PASSING_NOTE = 10;

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    /**
     * Note de passage effective d'une classe (jamais null : défaut 10).
     */
    public function resolveForClass(SchoolClassPeriod $schoolClassPeriod): int
    {
        return $this->resolveForClassWithSource($schoolClassPeriod)['value'];
    }

    /**
     * Note de passage effective d'une classe avec son origine
     * ('class' = override de la classe, 'school' = réglage école/année,
     * 'default' = valeur par défaut 10, aucun des deux niveaux défini).
     *
     * @return array{value: int, source: 'class'|'school'|'default'}
     */
    public function resolveForClassWithSource(SchoolClassPeriod $schoolClassPeriod): array
    {
        if ($schoolClassPeriod->getPassingNote() !== null) {
            return ['value' => $schoolClassPeriod->getPassingNote(), 'source' => 'class'];
        }

        $note = $this->resolveForPeriod($schoolClassPeriod->getSchool(), $schoolClassPeriod->getPeriod());
        if ($note === null) {
            return ['value' => self::DEFAULT_PASSING_NOTE, 'source' => 'default'];
        }

        return ['value' => $note, 'source' => 'school'];
    }

    /**
     * Note de passage effective d'une classe (défaut 10 si non configurée).
     */
    public function requireForClass(SchoolClassPeriod $schoolClassPeriod): int
    {
        return $this->resolveForClass($schoolClassPeriod);
    }

    /**
     * Réglage école/année seul (SchoolPeriodSettings), ou null si absent
     * (pas de ligne, ligne sans valeur, ou école/période indéterminées).
     */
    public function resolveForPeriod(?School $school, ?SchoolPeriod $period): ?int
    {
        if ($school === null || $period === null) {
            return null;
        }

        $settings = $this->entityManager
            ->getRepository(SchoolPeriodSettings::class)
            ->findOneBy(['school' => $school, 'period' => $period]);

        return $settings?->getPassingNote();
    }
}
