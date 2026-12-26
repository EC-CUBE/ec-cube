<?php

declare(strict_types=1);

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

namespace Eccube\Tests\Form\Type;

use Eccube\Form\Type\Admin\TaxRuleType;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Form\FormInterface;

final class TaxRuleTypeTest extends AbstractTypeTestCase
{
    /** @var array デフォルト値（正常系）を設定 */
    protected ?array $formData = [
        'tax_rate' => 10,
        'calc_rule' => 1,
        'apply_date' => [
            'date' => '2014-04-01',
            'time' => '00:00',
        ],
    ];

    protected ?FormInterface $form = null;

    protected function setUp(): void
    {
        parent::setUp();
        // CSRF tokenを無効にしてFormを作成
        $this->form = $this->formFactory
            ->createBuilder(TaxRuleType::class, null, [
                'csrf_protection' => false,
            ])
            ->getForm();
    }

    public function testGetNameValidTaxRule()
    {
        $this->assertSame('tax_rule', $this->form->getName());
    }

    public function testInValidDeliveryTaxRateBlank()
    {
        $this->formData['tax_rate'] = '';

        $this->form->submit($this->formData);
        $this->assertFalse($this->form->isValid());
    }

    public function testInValidDeliveryTaxRateOverMaxRength()
    {
        $this->formData['tax_rate'] = str_repeat('2', 101);

        $this->form->submit($this->formData);
        $this->assertFalse($this->form->isValid());
    }

    public function testInValidDeliveryTaxRateNotNumeric()
    {
        $this->formData['tax_rate'] = 'abcde';

        $this->form->submit($this->formData);
        $this->assertFalse($this->form->isValid());
    }

    public function testInValidDeliveryTaxRateHasMinus()
    {
        $this->formData['tax_rate'] = '-12345';

        $this->form->submit($this->formData);
        $this->assertFalse($this->form->isValid());
    }

    #[DataProvider(methodName: 'taxRateProvider')]
    public function testTaxRateRange(string $taxRate, bool $expected): void
    {
        $this->formData['tax_rate'] = $taxRate;

        $this->form->submit($this->formData);
        $this->assertSame($expected, $this->form->get('tax_rate')->isValid());
    }

    /**
     * @return \Iterator<string, array{string, bool}>
     */
    public static function taxRateProvider(): \Iterator
    {
        yield '下限' => ['0', true];
        yield '上限' => ['100', true];
        yield '上限を超える' => ['101', false];
    }
}
