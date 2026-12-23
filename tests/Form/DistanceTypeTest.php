<?php

namespace App\Tests\Form;

use App\Form\DistanceType;
use Locale;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Forms;

class DistanceTypeTest extends TestCase {

    private string $locale;

    protected function setUp(): void {
        $this->locale = Locale::getDefault();
        Locale::setDefault('de');
    }

    protected function tearDown(): void {
        Locale::setDefault($this->locale);
    }

    #[TestWith([ '3,46', 3.5 ])]
    #[TestWith([ '3.44', 3.4 ])]
    #[TestWith([ '0,04', 0.1 ])]
    #[TestWith([ '0', 0.0 ])]
    #[TestWith([ '', null ])]
    public function testDistanceIsRounded(string $input, float|null $expected): void {
        $form = Forms::createFormFactory()->create(DistanceType::class);

        $form->submit($input);

        $this->assertTrue($form->isSynchronized());
        $this->assertSame($expected, $form->getData());
    }

    public function testDistanceIsShownWithOneDecimalPlace(): void {
        $this->assertSame('5,1', Forms::createFormFactory()->create(DistanceType::class, 5.1)->createView()->vars['value']);
    }

    public function testTextIsRejected(): void {
        $form = Forms::createFormFactory()->create(DistanceType::class);

        $form->submit('nah');

        $this->assertFalse($form->isSynchronized());
    }
}
