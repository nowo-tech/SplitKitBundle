<?php

declare(strict_types=1);

namespace App\Form;

use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;

/**
 * "Record a settlement": a payment made outside the app, from a member to another one. The hidden `key` is the
 * idempotency key: the controller puts a fresh UUID in it on every render, so a double submit of the same page is a
 * replay and never a second payment. FormKit form (profile `demo`) with CSRF.
 *
 * @extends AbstractType<array{from?: string, to?: string, amount?: string, note?: ?string, key?: string}>
 */
#[FormKitConfig('demo')]
final class SettlementType extends AbstractType
{
    use FormOptionsTrait;

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var array<string, string> $members */
        $members = $options['members'];
        $this->addWithDefaults($builder, 'from', ChoiceType::class, [
            'label'       => 'Who paid',
            'choices'     => $members,
            'placeholder' => false,
            'help'        => false,
        ]);
        $this->addWithDefaults($builder, 'to', ChoiceType::class, [
            'label'       => 'Who received',
            'choices'     => $members,
            'placeholder' => false,
            'help'        => false,
        ]);
        $this->addWithDefaults($builder, 'amount', TextType::class, [
            'label'       => 'Payment amount',
            'placeholder' => false,
            'help'        => 'In ' . $options['currency'] . '; at most what is pending between the two',
            'constraints' => [
                new NotBlank(message: 'Enter the amount.'),
                new Regex(pattern: '/\A\d{1,12}(?:[.,]\d{1,' . $options['exponent'] . '})?\z/D', message: 'Use digits and at most ' . $options['exponent'] . ' decimals, e.g. 10,00.'),
            ],
            'attr'        => ['inputmode' => 'decimal', 'autocomplete' => 'off'],
        ]);
        $this->addWithDefaults($builder, 'note', TextType::class, [
            'label'       => 'Note',
            'placeholder' => false,
            'required'    => false,
            'help'        => false,
            'constraints' => [new Length(max: 200)],
            'attr'        => ['maxlength' => 200],
        ]);
        $this->addWithDefaults($builder, 'key', HiddenType::class, [
            'constraints' => [new NotBlank(), new Regex(pattern: '/\A[\x21-\x7E]{1,255}\z/D')],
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
