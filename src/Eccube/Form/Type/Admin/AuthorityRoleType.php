<?php

/*
 * This file is part of EC-CUBE
 *
 * Copyright(c) EC-CUBE CO.,LTD. All Rights Reserved.
 *
 * http://www.ec-cube.co.jp/
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Eccube\Form\Type\Admin;

use Eccube\Entity\AuthorityRole;
use Eccube\Entity\Master\Authority;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

class AuthorityRoleType extends AbstractType
{
    /**
     * {@inheritdoc}
     *
     * @param array<string, mixed> $options
     */
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('Authority', EntityType::class, [
                'class' => Authority::class,
                'expanded' => false,
                'multiple' => false,
                'required' => false,
                'placeholder' => 'common.select',
            ])
            ->add('deny_url', TextType::class, [
                'required' => false,
                'constraints' => [
                    new Regex(pattern: '/^\\/.*/', message: trans('admin.setting.system.authority.deny_url_is_invalid')),
                    // AuthorityVoter は拒否URLを正規表現として照合し、照合できない値はすべてのURLを拒否する。
                    // 正規表現として不正な値は、保存する時点で気付けるようにする。
                    new Callback(callback: static function (mixed $denyUrl, ExecutionContextInterface $context): void {
                        if (!is_string($denyUrl) || '' === $denyUrl) {
                            return;
                        }
                        $pattern = '/^('.str_replace('/', '\\/', $denyUrl).')/i';
                        if (false === @preg_match($pattern, '')) {
                            $context->buildViolation(trans('admin.setting.system.authority.deny_url_is_invalid_regex'))
                                ->addViolation();
                        }
                    }),
                ],
            ])
            ->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event): void {
                $form = $event->getForm();

                $Authority = $form['Authority']->getData();
                $denyUrl = $form['deny_url']->getData();

                if (!$Authority && !empty($denyUrl)) {
                    $form['Authority']->addError(new FormError(trans('admin.setting.system.authority.authority_not_selected')));
                } elseif ($Authority && empty($denyUrl)) {
                    $form['deny_url']->addError(new FormError(trans('admin.setting.system.authority.deny_url_is_empty')));
                }
            })
        ;
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => AuthorityRole::class,
        ]);
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function getBlockPrefix(): string
    {
        return 'admin_authority_role';
    }
}
