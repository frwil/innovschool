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
 *   → null : non définie, l'impression des bulletins l'exige.
 *
 * La résolution part du SchoolClassPeriod lui-même (son école et sa période),
 * jamais du contexte de session : le worker asynchrone peut ainsi résoudre
 * sans session, et on ne mélange pas l'école courante avec celle de la classe.
 */
class PassingNoteResolver
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    /**
     * Note de passage effective d'une classe, ou null si non définie.
     */
    public function resolveForClass(SchoolClassPeriod $schoolClassPeriod): ?int
    {
        return $this->resolveForClassWithSource($schoolClassPeriod)['value'] ?? null;
    }

    /**
     * Note de passage effective d'une classe avec son origine
     * ('class' = override de la classe, 'school' = réglage école/année),
     * ou null si aucun des deux niveaux n'est défini.
     *
     * @return array{value: int, source: 'class'|'school'}|null
     */
    public function resolveForClassWithSource(SchoolClassPeriod $schoolClassPeriod): ?array
    {
        if ($schoolClassPeriod->getPassingNote() !== null) {
            return ['value' => $schoolClassPeriod->getPassingNote(), 'source' => 'class'];
        }

        $note = $this->resolveForPeriod($schoolClassPeriod->getSchool(), $schoolClassPeriod->getPeriod());
        if ($note === null) {
            return null;
        }

        return ['value' => $note, 'source' => 'school'];
    }

    /**
     * Note de passage effective d'une classe ; lève une exception claire si
     * elle n'est définie ni au niveau de la classe ni au niveau école/année.
     */
    public function requireForClass(SchoolClassPeriod $schoolClassPeriod): int
    {
        $note = $this->resolveForClass($schoolClassPeriod);
        if ($note === null) {
            throw new \InvalidArgumentException(
                'La note de passage n\'est définie ni pour cette classe, ni pour l\'école/année.'
            );
        }

        return $note;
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
