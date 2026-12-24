<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Casts\AsEncryptedArrayObject;
use Illuminate\Database\Eloquent\Casts\AsEncryptedCollection;
use Illuminate\Database\Eloquent\Casts\AsEnumCollection;
use Illuminate\Database\Eloquent\Casts\AsStringable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Mothtrap\Serializer;
use Mothtrap\Tests\Fixtures\AppObject;
use Mothtrap\Tests\Fixtures\Customer;
use Mothtrap\Tests\Fixtures\Mask;
use Mothtrap\Tests\Fixtures\MaskedSize;
use Mothtrap\Tests\Fixtures\MasksPhone;
use Mothtrap\Tests\Fixtures\Order;
use Mothtrap\Tests\Fixtures\Size;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An accessor or a cast of the app can hide a value. The event has a marker,
 * and not the value of the database.
 */
final class ModelAttributesTest extends TestCase
{
    private const ROW = [
        'id' => 7,
        'tax_number' => 'private',
        'birth_place' => 'private',
        'birthPlace' => 'private',
        'home_phone' => 'private',
        'work_phone' => 'private',
        'iban' => 'private',
        'passport' => 'private',
        'level' => 'large',
        'city' => 'Lima',
    ];

    private const OUT = [
        'id' => 7,
        'tax_number' => '[Accessor]',
        'birth_place' => '[Accessor]',
        'birthPlace' => '[Accessor]',
        'home_phone' => '[Accessor]',
        'work_phone' => '[Accessor]',
        'iban' => '[Cast]',
        'passport' => '[Cast]',
        'level' => 'large',
        'city' => 'Lima',
    ];

    protected function setUp(): void
    {
        AppObject::$calls = [];
    }

    /**
     * @return iterable<string, array{Model}>
     */
    public static function customers(): iterable
    {
        yield 'the class' => [new Customer()];
        yield 'a child class' => [new class extends Customer {}];
    }

    #[DataProvider('customers')]
    public function test_a_value_with_an_accessor_or_a_cast_of_the_app_becomes_a_marker(Model $customer): void
    {
        $customer->setRawAttributes(self::ROW);
        $out = ['__class' => Serializer::className($customer)] + self::OUT;

        self::assertSame($out, Serializer::value($customer));
        self::assertSame([$out, $out], Serializer::value(new Collection([$customer, $customer])));
        self::assertSame([], AppObject::$calls);
        // Eloquent hides the same values. It hides birthPlace only when the app reads that name.
        self::assertStringNotContainsString('private', (string) json_encode($customer->makeHidden('birthPlace')));
    }

    public function test_a_trait_in_a_class_with_no_name(): void
    {
        $model = (new class extends Model {
            use MasksPhone;
        })->setRawAttributes(['home_phone' => 'private', 'work_phone' => 'private', 'city' => 'Lima']);

        self::assertSame(
            ['__class' => Model::class . '@anonymous', 'home_phone' => '[Accessor]', 'work_phone' => '[Accessor]', 'city' => 'Lima'],
            Serializer::value($model),
        );
        self::assertSame([], AppObject::$calls);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function casts(): iterable
    {
        foreach ([
            'int', 'Boolean', 'decimal:2', 'array', 'json:unicode', 'collection', 'date', 'datetime', 'datetime:Y-m-d',
            'immutable_datetime:H:i', 'timestamp', 'hashed', AsArrayObject::class, AsCollection::class, AsStringable::class,
            Size::class, AsEnumCollection::class . ':' . Size::class, '\\' . AsStringable::class,
        ] as $cast) {
            yield $cast => [$cast, 'raw'];
        }
        foreach (['encrypted', 'encrypted:array', AsEncryptedCollection::class, AsEncryptedArrayObject::class] as $cast) {
            yield $cast => [$cast, '[Encrypted]'];
        }
        foreach ([
            Mask::class, Mask::class . ':1,2', '\\' . Mask::class, MaskedSize::class, 'Not\A\Class', 'unknown',
            AsCollection::class . ':' . Collection::class . ',' . Mask::class, AsCollection::class . ':App\Notes',
        ] as $cast) {
            yield $cast => [$cast, '[Cast]'];
        }
    }

    #[DataProvider('casts')]
    public function test_the_marker_of_each_cast(string $cast, string $expected): void
    {
        $order = Order::of(['value' => 'raw', 'other' => 'x'])->mergeCasts(['value' => $cast]);

        self::assertSame(['__class' => Order::class, 'value' => $expected, 'other' => 'x'], Serializer::value($order));
    }

    public function test_the_cast_of_one_object_does_not_change_another_object(): void
    {
        $plain = Order::of(['value' => 'raw']);
        $masked = Order::of(['value' => 'raw'])->mergeCasts(['value' => Mask::class]);

        self::assertSame(
            [['__class' => Order::class, 'value' => '[Cast]'], ['__class' => Order::class, 'value' => 'raw']],
            Serializer::value(new Collection([$masked, $plain])),
        );
    }

    public function test_an_attribute_with_a_marker_obeys_the_hidden_rule(): void
    {
        $customer = (new Customer())->setRawAttributes(self::ROW)->setVisible(['id', 'iban', 'tax_number'])->setHidden(['iban']);

        self::assertSame(['__class' => Customer::class, 'id' => 7, 'tax_number' => '[Accessor]'], Serializer::value($customer));
    }
}
