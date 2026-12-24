<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use DateTimeImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Fluent;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use Illuminate\Support\Stringable as LaravelStringable;
use Mothtrap\Client;
use Mothtrap\Options;
use Mothtrap\Serializer;
use Mothtrap\Tests\Fixtures\AppObject;
use Mothtrap\Tests\Fixtures\CountingCollection;
use Mothtrap\Tests\Fixtures\Model;
use Mothtrap\Tests\Fixtures\ModelWithOwnHidden;
use Mothtrap\Tests\Fixtures\Paginator;
use Mothtrap\Transport\MemoryTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\UuidV7;

/**
 * The serializer reads the data of an object and runs no code of it. In a
 * healthy request, a breadcrumb must run no query of the app.
 */
final class NoAppCodeTest extends TestCase
{
    protected function setUp(): void
    {
        AppObject::$calls = [];
    }

    /**
     * @return iterable<string, array{object, mixed}>
     */
    public static function objects(): iterable
    {
        $model = new Model(['id' => 7, 'total' => 12]);
        $out = ['__class' => Model::class, 'id' => 7, 'total' => 12];

        yield 'an object with code in all its methods' => [new AppObject(), '[' . AppObject::class . ']'];
        yield 'a model' => [$model, $out];
        yield 'a model with $hidden' => [new Model(['id' => 7, 'notes' => 'x'], hidden: ['notes']), ['__class' => Model::class, 'id' => 7]];
        yield 'a model with $visible' => [new Model(['id' => 7, 'notes' => 'x'], visible: ['id']), ['__class' => Model::class, 'id' => 7]];
        yield 'a model with its own getHidden()' => [new ModelWithOwnHidden(['id' => 7, 'notes' => 'x']), '[' . ModelWithOwnHidden::class . ']'];
        yield 'a collection of models' => [new CountingCollection([$model, $model]), [$out, $out]];
        yield 'a paginator with a collection' => [new Paginator(new CountingCollection([$model])), [$out]];
        yield 'a paginator with an array' => [new Paginator(['a' => 1]), ['a' => 1]];
        yield 'a paginator with another object' => [new Paginator(new \ArrayObject([1])), '[ArrayObject]'];
        yield 'a paginator with no items' => [new Paginator(null), '[' . Paginator::class . ']'];
    }

    #[DataProvider('objects')]
    public function test_the_serializer_calls_no_method_of_an_object(object $object, mixed $expected): void
    {
        self::assertSame($expected, Serializer::value($object));
        self::assertSame([], AppObject::$calls);
    }

    #[DataProvider('objects')]
    public function test_a_breadcrumb_and_an_event_call_no_method_of_an_object(object $object, mixed $expected): void
    {
        $transport = new MemoryTransport();
        $client = new Client(new Options(['transport' => $transport]));
        $client->addBreadcrumb('step', data: ['object' => $object]);
        $client->getScope()->setExtra('object', $object);
        $client->captureMessage('x', params: ['object' => $object]);
        $client->captureException(new \RuntimeException('x'));
        $client->flush();

        self::assertCount(2, $transport->events());
        self::assertSame($expected, $transport->events()[1]['extra']['object']);
        self::assertSame($expected, $transport->events()[1]['breadcrumbs'][0]['data']['object']);
        self::assertSame([], AppObject::$calls);
    }

    public function test_the_value_types_of_the_libraries_give_their_text(): void
    {
        $uuid = '0193f3a4-7c1e-7b3a-9d52-3f1c2b4a5d6e';
        $values = [
            'ramsey' => Uuid::fromString($uuid),
            'ramsey read' => (static function (UuidInterface $id): UuidInterface {
                $id->getVersion();

                return $id;
            })(Uuid::fromString($uuid)),
            'symfony' => UuidV7::fromString($uuid),
            'ulid' => Ulid::fromString('01JFSTR7S0F9X5J2Z6Q8W3K4MN'),
            'stringable' => Str::of('some text'),
        ];
        $expected = ['ramsey' => $uuid, 'ramsey read' => $uuid, 'symfony' => $uuid, 'ulid' => '01JFSTR7S0F9X5J2Z6Q8W3K4MN', 'stringable' => 'some text'];

        self::assertSame($expected, Serializer::value($values));
        self::assertSame(Serializer::MAX_STRING, strlen((string) Serializer::value(Str::of(str_repeat('x', 5000)))));
    }

    public function test_a_subclass_of_the_app_and_a_broken_value_type_give_the_class_name(): void
    {
        $subclass = new class ('x') extends LaravelStringable {
            public function __toString(): string
            {
                throw new \LogicException('the code of the app');
            }
        };
        $broken = Str::of('x');
        (new \ReflectionProperty(LaravelStringable::class, 'value'))->setValue($broken, new \stdClass());

        self::assertSame(['[' . LaravelStringable::class . '@anonymous]', '[' . LaravelStringable::class . ']'], Serializer::value([$subclass, $broken]));
    }

    public function test_the_collections_of_laravel(): void
    {
        $read = 0;
        $lazy = LazyCollection::make(static function () use (&$read): \Generator {
            $read++;
            yield 1;
        });

        self::assertSame(
            ['list' => [1, 2], 'map' => ['a' => 1], 'lazy' => '[' . LazyCollection::class . ']', 'fluent' => '[' . Fluent::class . ']'],
            Serializer::value(['list' => new Collection([1, 2]), 'map' => new Collection(['a' => 1]), 'lazy' => $lazy, 'fluent' => new Fluent(['a' => 1])]),
        );
        self::assertSame(0, $read);
    }

    public function test_a_large_collection_gives_its_first_items(): void
    {
        $collection = new CountingCollection(range(1, 3000));
        $value = Serializer::value($collection);

        self::assertIsArray($value);
        self::assertCount(Serializer::MAX_KEYS + 1, $value);
        self::assertSame('[2900 more items]', $value[Serializer::MAX_KEYS]);
        self::assertSame(0, $collection->calls);
    }

    public function test_a_generator_and_a_cursor_do_not_move(): void
    {
        $read = 0;
        $rows = (static function () use (&$read): \Generator {
            foreach ([1, 2, 3] as $row) {
                $read++;
                yield $row;
            }
        })();
        $cursor = new \IteratorIterator($rows);

        self::assertSame(['rows' => '[Generator]', 'cursor' => '[IteratorIterator]'], Serializer::value(['rows' => $rows, 'cursor' => $cursor]));
        self::assertSame(0, $read);
        self::assertSame([1, 2, 3], iterator_to_array($rows));
    }

    public function test_a_date_uses_the_format_of_php(): void
    {
        $date = new class ('2026-12-23T10:00:00+01:00') extends DateTimeImmutable {
            public function format(string $format): string
            {
                throw new \LogicException('the code of the app');
            }
        };
        $broken = new class extends DateTimeImmutable {
            public function __construct() {}
        };

        self::assertSame('2026-12-23T10:00:00.000+01:00', Serializer::value($date));
        self::assertSame('[DateTimeImmutable@anonymous]', Serializer::value($broken));
    }

    #[RequiresPhp('>= 8.4.0')]
    public function test_a_lazy_object_does_not_start_and_a_property_hook_does_not_run(): void
    {
        $started = 0;
        $class = new \ReflectionClass(eval('return new class { public int $id = 1; };'));
        $ghost = $class->newLazyGhost(static function () use (&$started): void {
            $started++;
        });
        $proxy = $class->newLazyProxy(static function () use (&$started, $class): object {
            $started++;

            return $class->newInstance();
        });
        $hooked = eval('return new class {
            public string $id = "7";
            public string $phone = "555" { get => throw new \LogicException("the code of the app, not " . $this->phone); }
            public string $virtual { get => throw new \LogicException("the code of the app"); }
        };');

        self::assertSame(['[class@anonymous]', '[class@anonymous]'], Serializer::value([$ghost, $proxy]));
        self::assertSame(0, $started);
        self::assertSame(['__class' => 'class@anonymous', 'id' => '7'], Serializer::value($hooked));
    }

    public function test_a_placeholder_gets_the_text_of_an_object_but_never_reads_a_model_or_a_collection(): void
    {
        $transport = new MemoryTransport();
        $client = new Client(new Options(['transport' => $transport]));
        $id = new class implements \Stringable {
            public function __toString(): string
            {
                return 'id-7';
            }
        };
        $broken = new class implements \Stringable {
            public function __toString(): string
            {
                throw new \LogicException('no text');
            }
        };
        $client->captureMessage('Order {id} of {model} in {list}, {broken}', params: [
            'id' => $id, 'model' => new Model(['id' => 7]), 'list' => new Paginator([1]), 'broken' => $broken,
        ]);
        $client->flush();

        self::assertSame(
            'Order id-7 of [' . Model::class . '] in [' . Paginator::class . '], [Stringable@anonymous]',
            $transport->events()[0]['message']['formatted'],
        );
        self::assertSame([], AppObject::$calls);
    }
}
