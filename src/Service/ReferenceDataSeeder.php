<?php

namespace App\Service;

use App\Contract\DefaultDataTitle;
use App\Entity\Classe;
use App\Entity\CoreUpdate;
use App\Entity\EvaluationAppreciationBareme;
use App\Entity\EvaluationAppreciationTemplate;
use App\Entity\Module;
use App\Entity\ReportCardTemplate;
use App\Entity\SchoolEvaluationFrame;
use App\Entity\SchoolEvaluationTime;
use App\Entity\SectionCategorySubject;
use App\Entity\StudyLevel;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\String\Slugger\SluggerInterface;

/**
 * Données de référence d'une installation (idempotent) : modules, niveaux
 * d'études (sections, classes, groupes, matières), cadres et séquences
 * d'évaluation, marqueur de version cœur.
 *
 * Appelé par le wizard d'installation (finish) et par les commandes
 * app:pinstall / app:seed-reference-data. Ne crée JAMAIS d'utilisateur.
 */
class ReferenceDataSeeder
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private SluggerInterface $slugger,
    ) {
    }

    public function seed(): array
    {
        $message = [];

        // Modules (admission, cartes scolaires, emploi du temps)
        foreach (['admission', 'registration_card', 'timetable'] as $name) {
            if (!$this->entityManager->getRepository(Module::class)->find($name)) {
                $this->entityManager->persist((new Module())->setName($name)->setEnabled(true));
                $message[] = 'Module ' . $name;
            }
        }

        // Marqueur de version cœur (page Mise à jour)
        if (null === $this->entityManager->getRepository(CoreUpdate::class)->findOneBy([])) {
            $this->entityManager->persist((new CoreUpdate())->setVersion('0.0.0'));
            $message[] = 'CoreUpdate';
        }

        // Niveaux d'études : sections (StudyLevel) → classes (Classe) → matières.
        $primaire = $this->entityManager->getRepository(StudyLevel::class)
            ->findOneBy(['slug' => $this->slugger->slug('Primaire')]);
        if (null === $primaire) {
            foreach ($this->getSectionsList() as $item) {
                $section = (new StudyLevel())->setName($item['name'])->setSlug($this->slugger->slug($item['name']));
                $this->entityManager->persist($section);

                foreach ($item[DefaultDataTitle::CLASSES] as $classes) {
                    $classe = (new Classe())
                        ->setName($classes['name'])
                        ->setSlug($this->slugger->slug($classes['name']))
                        ->setStudyLevel($section);
                    $this->entityManager->persist($classe);

                    // Les groupes ne sont qu'un regroupement de matières dans
                    // les données : les matières s'attachent à la classe.
                    $subjects = [];
                    foreach ($classes[DefaultDataTitle::GROUPS] as $groups) {
                        foreach ($groups[DefaultDataTitle::SUBJECTS] as $subjectName) {
                            $subjects[] = $subjectName;
                        }
                    }
                    foreach (array_unique($subjects) as $subjectName) {
                        $subject = (new SectionCategorySubject())
                            ->setName($subjectName)
                            ->setSlug($this->slugger->slug($subjectName))
                            ->setSectionCategory($classe);
                        $this->entityManager->persist($subject);
                    }
                }
            }
            $message[] = 'Niveaux d\'études (sections, classes, matières)';
        }

        // Cadres d'évaluation (trimestres)
        if ($this->entityManager->getRepository(SchoolEvaluationFrame::class)->count([]) === 0) {
            foreach (['Premier trimestre', 'Deuxième trimestre', 'Troisième trimestre'] as $item) {
                $this->entityManager->persist(
                    (new SchoolEvaluationFrame())->setName($item)->setSlug($this->slugger->slug($item))
                );
            }
            $message[] = 'Cadres d\'évaluation';
        }

        // Modèles d'appréciation + barèmes + modèles de bulletins (A, B, C, D) :
        // données de référence de l'installation (idempotent par nom).
        $this->seedAppreciationsAndReportCards($message);

        // Séquences d'évaluation (14)
        if ($this->entityManager->getRepository(SchoolEvaluationTime::class)->count([]) === 0) {
            for ($i = 1; $i <= 14; $i++) {
                $name = $this->sequenceName($i);
                $this->entityManager->persist(
                    (new SchoolEvaluationTime())->setName($name)->setSlug($this->slugger->slug($name))
                );
            }
            $message[] = 'Séquences d\'évaluation';
        }

        $this->entityManager->flush();

        return $message;
    }

    /**
     * Modèles d'appréciation (avec leurs barèmes) et modèles de bulletins
     * A/B/C/D — données de référence créées à l'installation, idempotentes
     * par nom.
     *
     * @param list<string> $message
     */
    private function seedAppreciationsAndReportCards(array &$message): void
    {
        $apprRepo = $this->entityManager->getRepository(EvaluationAppreciationTemplate::class);
        $apprByName = [];
        foreach ([
            ['name' => 'modèle APC Primaire', 'enabled' => true],
            ['name' => 'modèle Secondaire', 'enabled' => false],
        ] as $item) {
            $template = $apprRepo->findOneBy(['name' => $item['name']]);
            if ($template === null) {
                $template = (new EvaluationAppreciationTemplate())
                    ->setName($item['name'])
                    ->setEnabled($item['enabled']);
                $this->entityManager->persist($template);
            }
            $apprByName[$item['name']] = $template;
        }
        $this->entityManager->flush();

        $baremeRepo = $this->entityManager->getRepository(EvaluationAppreciationBareme::class);
        $baremes = [
            'modèle APC Primaire' => [
                [11, 'NA', 'NON ACQUIS'],
                [15, 'ECA', 'EN COURS D\'ACQUISITION'],
                [17, 'A', 'ACQUIS'],
                [20, 'A+', 'EXPERT'],
            ],
            'modèle Secondaire' => [
                [10, 'D', 'CNA (COMPETENCES NON ACQUISES)'],
                [12, 'C', 'CMA (COMPETENCES MOYENNEMENT ACQUISES)'],
                [14, 'C+', 'CA (COMPETENCES ACQUISES)'],
                [15, 'B', 'CBA (COMPETENCES BIEN ACQUISES)'],
                [16, 'B+', 'CBA (COMPETENCES BIEN ACQUISES)'],
                [18, 'A', 'CTBA (COMPETENCES TRES BIEN ACQUISES)'],
                [20, 'A+', 'CTBA (COMPETENCES TRES BIEN ACQUISES)'],
            ],
        ];
        foreach ($baremes as $templateName => $rows) {
            foreach ($rows as [$maxNote, $value, $fullValue]) {
                $exists = $baremeRepo->findOneBy([
                    'evaluationAppreciationTemplate' => $apprByName[$templateName],
                    'evaluationAppreciationMaxNote' => $maxNote,
                ]);
                if ($exists === null) {
                    $this->entityManager->persist(
                        (new EvaluationAppreciationBareme())
                            ->setEvaluationAppreciationTemplate($apprByName[$templateName])
                            ->setEvaluationAppreciationMaxNote($maxNote)
                            ->setEvaluationAppreciationValue($value)
                            ->setEvaluationAppreciationFullValue($fullValue)
                    );
                }
            }
        }
        $this->entityManager->flush();

        $cardRepo = $this->entityManager->getRepository(ReportCardTemplate::class);
        $cards = [
            ['name' => 'A', 'description' => 'Primaire', 'template' => 'modèle APC Primaire'],
            ['name' => 'B', 'description' => 'Secondaire v1', 'template' => 'modèle Secondaire'],
            ['name' => 'C', 'description' => 'Secondaire V2', 'template' => 'modèle Secondaire'],
        ];
        foreach ($cards as $card) {
            if ($cardRepo->findOneBy(['name' => $card['name']]) === null) {
                $this->entityManager->persist(
                    (new ReportCardTemplate())
                        ->setName($card['name'])
                        ->setDescription($card['description'])
                        ->setEvaluationAppreciationTemplate($apprByName[$card['template']])
                );
            }
        }
        if ($cardRepo->findOneBy(['name' => 'D']) === null) {
            $this->entityManager->persist(
                (new ReportCardTemplate())
                    ->setName('D')
                    ->setDescription('Primaire APC')
                    ->setEvaluationAppreciationTemplate($apprByName['modèle APC Primaire'])
                    ->setHeaderLeft('REPUBLIC OF CAMEROON')
                    ->setHeaderRight('REPUBLIQUE DU CAMEROUN')
                    ->setNationalMottoLeft('PEACE - WORK - FATHERLAND')
                    ->setNationalMottoRight('PAIX - TRAVAIL - PATRIE')
                    ->setHeaderTitle('REPORT CARD / BULLETIN DE NOTES')
                    ->setAdditionalHeaderLeft('<p>MINISTRY OF BASIC EDUCATION</p><p>REGIONAL DELEGATION OF CENTRE</p><p>DIVISIONAL DELEGATION OF MFOUNDI</p><p>BASIC EDUCATION DISTRICT INSPECTION OF YDÉ 7</p>')
                    ->setAdditionalHeaderRight('<p >MINISTERE DE L\'EDUCATION DE BASE</p><p >DELEGATION REGIONALE DU CENTRE</p><p >DELEGATION DEPARTEMENTALE DU MFOUNDI</p><p>INSPECTION D’ARRONDISSEMENT DE L’ÉDUCATION DE BASE DE YDÉ 7</p>')
            );
        }
        $this->entityManager->flush();

        $message[] = 'Modèles d\'appréciation et de bulletins (A, B, C, D)';
    }

    private function sequenceName(int $i): string    {
        return match ($i) {
            1 => 'Première séquence',
            2 => 'Deuxième séquence',
            3 => 'Troisième séquence',
            4 => 'Quatrième séquence',
            5 => 'Cinquième séquence',
            6 => 'Sixième séquence',
            7 => 'Septième séquence',
            8 => 'Huitième séquence',
            9 => 'Neuvième séquence',
            10 => 'Dixième séquence',
            11 => 'Onzième séquence',
            12 => 'Douzième séquence',
            13 => 'Treizième séquence',
            14 => 'Quatorzième séquence',
        };
    }

    private function getSectionsList(): array
    {
        return [
            [
                'name' => 'Primaire',
                DefaultDataTitle::CLASSES => [
                    [
                        'name' => 'SIL',
                        DefaultDataTitle::GROUPS => [
                            [
                                'name' => 'PRATIQUER LES ACTIVITES ET ARTISTIQUES',
                                DefaultDataTitle::SUBJECTS => ['Pratiquer les activités artistiques C6B'],
                            ],
                            [
                                'name' => 'PRATIQUER LES ACTIVITES PHYSIQUES, SPORTIVES ET ARTISTIQUES',
                                DefaultDataTitle::SUBJECTS => [
                                    'Pratiquer les activités physiques, sportives pour les apprenants aptes C6A1',
                                    'Pratiquer les activités physiques, sportives pour les apprenants Inaptes C6A2',
                                ],
                            ],
                            [
                                'name' => 'UTILISER LES CONCEPTS ET LES OUTILS DE TECHNOLOGIES DE L\'INFORMATION ET DE LA COMMUNICATION ',
                                DefaultDataTitle::SUBJECTS => ['Utiliser les concepts de base et les outils des TIC C5'],
                            ],
                            [
                                'name' => 'DEMONTRER L\'AUTONOMIE, L\'ESPRIT D\'INITIATIVE, DE CREACTIVITE ET D\' ENTREPRENEURIAT ',
                                DefaultDataTitle::SUBJECTS => ['Démontrer l\'autonomie, l\'esprit d\'initiative, de créactivité et d\'entrepreunariat C4'],
                            ],
                            [
                                'name' => 'PRATIQUER LES VALEURS SOCIALES ET CITOYENNES',
                                DefaultDataTitle::SUBJECTS => [
                                    'Pratiquer les valeurs sociales C3a',
                                    'Pratiquer les valeurs citoyennes C3b',
                                ],
                            ],
                            [
                                'name' => 'UTILISER LES NOTIONS DE BASE EN MATHEMATIQUES, SCIENCES ET TECHNOLOGIES',
                                DefaultDataTitle::SUBJECTS => [
                                    'Utiliser les notions de base en mathématiques C2a',
                                    'Utiliser les notions de base en sciences et technologies C2b',
                                ],
                            ],
                            [
                                'name' => 'COMMUNIQUER EN FRANCAIS ET ANGLAIS ET PRATIQUER AU MOINS UNE LANGUE NATIONALE',
                                DefaultDataTitle::SUBJECTS => [
                                    'COMMUNIQUER EN FRACAIS C1A',
                                    'Communicate in english C1b',
                                    'Pratiquer une langue nationale C1c',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            [
                'name' => 'Secondaire général',
                DefaultDataTitle::CLASSES => [
                    [
                        'name' => '6 eme',
                        DefaultDataTitle::GROUPS => [
                            [
                                'name' => 'ENSEIGNEMENT LITTERAIRE',
                                DefaultDataTitle::SUBJECTS => ['ECM', 'ETUDE DE TEXTE', 'EXPRESSION ORALE', 'HIST/GEO', 'ORTHOGRAPHE', 'ANGLAIS', 'EXPRESSION ECRITE'],
                            ],
                            [
                                'name' => 'ENSEIGNEMENT SCIENTIFIQUE',
                                DefaultDataTitle::SUBJECTS => ['SVT', 'INFORMATIQUE', 'MATHEMATIQUES'],
                            ],
                            [
                                'name' => 'ENSEIGNEMENTS DIVERS',
                                DefaultDataTitle::SUBJECTS => ['SPORTS', 'ESF', 'EVAI', 'LCN', 'TRAVAIL MANUEL'],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
}
