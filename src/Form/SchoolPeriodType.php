<?php

namespace App\Form;

use App\Entity\SchoolPeriod;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class SchoolPeriodType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', null, [
                'label'    => 'Nom',
                'disabled' => $options['lock_name'],
                'attr'     => $options['readonly_name'] ? ['readonly' => 'readonly'] : [],
            ])
        ;

        // En création, le nom est déterminé automatiquement à partir d'une
        // période source et d'un sens (précédente / suivante). En édition le
        // nom est verrouillé : ces champs n'ont pas lieu d'être.
        if ($options['mode'] === 'create' && $options['has_periods']) {
            $builder
                ->add('source_period_id', ChoiceType::class, [
                    'label'         => 'Année source',
                    'mapped'        => false,
                    'choices'       => $options['period_choices'],
                    'placeholder'   => 'Sélectionner une année scolaire',
                    'required'      => true,
                ])
                ->add('direction', ChoiceType::class, [
                    'label'    => 'Année à créer',
                    'mapped'   => false,
                    'choices'  => [
                        'La suivante (année source + 1)'  => 'next',
                        'La précédente (année source − 1)' => 'previous',
                    ],
                    'required' => true,
                ])
            ;
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'    => SchoolPeriod::class,
            'lock_name'     => false,
            'readonly_name' => false,
            'mode'          => 'create', // create | edit
            'has_periods'   => false,
            'period_choices'=> [],      // id => nom des périodes existantes (création)
        ]);
    }
}
