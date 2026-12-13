<?php

declare(strict_types=1);

namespace App\Form;

use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Count;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;

/**
 * "Add an expense" (equal split): who paid, how much (a decimal text, parsed to minor units with integer arithmetic
 * in the controller) and who shares it. FormKit form (profile `demo`) with CSRF; the submit row is UiKit's
 * `form_actions` partial (primary first).
 *
 * @extends AbstractType<array{label?: ?string, amount?: string, payer?: string, participants?: list<string>}>
 */
#[FormKitConfig('demo')]
final class ExpenseType extends AbstractType
{
    use FormOptionsTrait;

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var array<string, string> $members */
        $members = $options['members'];
        $this->addWithDefaults($builder, 'label', TextType::class, [
            'label'       => 'What for',
            'placeholder' => false,
            'required'    => false,
            'help'        => false,
            'constraints' => [new Length(max: 200)],
            'attr'        => ['maxlength' => 200],
        ]);
        $this->addWithDefaults($builder, 'amount', TextType::class, [
            'label'       => 'Amount',
            'placeholder' => false,
            'help'        => 'In ' . $options['currency'] . ', e.g. 24,50',
            'constraints' => [
                new NotBlank(message: 'Enter the amount.'),
                new Regex(pattern: '/\A\d{1,12}(?:[.,]\d{1,' . $options['exponent'] . '})?\z/D', message: 'Use digits and at most ' . $options['exponent'] . ' decimals, e.g. 24,50.'),
            ],
            'attr'        => ['inputmode' => 'decimal', 'autocomplete' => 'off'],
        ]);
        $this->addWithDefaults($builder, 'payer', ChoiceType::class, [
            'label'       => 'Paid by',
            'choices'     => $members,
            'placeholder' => false,
            'help'        => false,
        ]);
        $this->addChoiceCheckboxes($builder, 'participants', [
            'label'       => 'Shared by',
            'choices'     => $members,
            'help'        => false,
            'constraints' => [new Count(min: 1, minMessage: 'Choose at least one participant.')],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'members'  => [],
            'currency' => 'EUR',
            'exponent' => 2,
        ]);
        $resolver->setAllowedTypes('members', 'array');
        $resolver->setAllowedTypes('currency', 'string');
        $resolver->setAllowedTypes('exponent', 'int');
    }
}
