<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use DateTimeImmutable;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Jsonable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Fluent;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use Illuminate\Support\Stringable as LaravelStringable;
use Mothtrap\Client;
use Mothtrap\Options;
use Mothtrap\Serializer;
use Mothtrap\Tests\Fixtures\AppObject;
use Mothtrap\Tests\Fixtures\HidesNotes;
use Mothtrap\Tests\Fixtures\Mask;
use Mothtrap\Tests\Fixtures\Order;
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
        $model = Order::of(['id' => 7, 'total' => 12]);
        $out = ['__class' => Order::class, 'id' => 7, 'total' => 12];
        $row = ['id' => 7, 'notes' => 'private', 5 => 'x'];
        $anonymous = '[' . Order::class . '@anonymous]';

        yield 'an object with code in all its methods' => [new AppObject(), '[' . AppObject::class . ']'];
        yield 'a model' => [$model, $out];
        yield 'a model with $hidden' => [Order::of($row)->setHidden(['notes', 5]), ['__class' => Order::class, 'id' => 7]];
        yield 'a model with $visible' => [Order::of($row)->setVisible(['id', 'notes'])->setHidden(['notes']), ['__class' => Order::class, 'id' => 7]];
        yield 'a model with a $visible that has no name' => [Order::of($row)->setVisible([null]), ['__class' => Order::class]];
        yield 'a model with public $hidden' => [new class ($row) extends Order {
            public $hidden = ['notes', 5];

            public function __construct(array $row = [])
            {
                parent::__construct();
                $this->setRawAttributes($row);
            }
        }, ['__class' => Order::class . '@anonymous', 'id' => 7]];
        yield 'a model with public $visible' => [(new class extends Order {
            public $visible = ['id'];
        })->setRawAttributes($row), ['__class' => Order::class . '@anonymous', 'id' => 7]];
        yield 'a model with a $hidden that is not an array' => [(new class extends Order {
            public $hidden = 'notes';

            public function initializeHidesAttributes(): void {}
        })->setRawAttributes($row), $anonymous];
        yield 'a collection of models' => [new EloquentCollection([$model, $model]), [$out, $out]];
        yield 'a paginator' => [new Paginator([$model], 15), [$out]];
        yield 'a paginator with the total' => [new LengthAwarePaginator(new EloquentCollection([$model]), 1, 15), [$out]];
        yield 'a paginator with a cursor' => [new CursorPaginator([$model], 15), [$out]];
        yield 'a paginator with private items' => [new Paginator(self::ownCollection($row), 15), '[' . Collection::class . '@anonymous]'];
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return Collection<array-key, mixed>
     */
    private static function ownCollection(array $row): Collection
    {
        return new class ($row) extends Collection {
            public function jsonSerialize(): array
            {
                AppObject::$calls[] = __FUNCTION__;

                return [];
            }
        };
    }

    /**
     * Objects that hide the text "private" with their own code.
     *
     * @return iterable<string, array{object}>
     */
    public static function privateObjects(): iterable
    {
        $row = ['id' => 7, 'notes' => 'private'];
        $models = [
            'getHidden()' => new class extends Order {
                public function getHidden(): array
                {
                    return ['notes'];
                }
            },
            'getVisible()' => new class extends Order {
                public function getVisible(): array
                {
                    return ['id'];
                }
            },
            'getAttributes()' => new class extends Order {
                public function getAttributes(): array
                {
                    return array_diff_key(parent::getAttributes(), ['notes' => 1]);
                }
            },
            'getArrayableItems()' => new class extends Order {
                protected function getArrayableItems(array $values): array
                {
                    return array_diff_key(parent::getArrayableItems($values), ['notes' => 1]);
                }
            },
            'attributesToArray() in a trait' => new class extends Order {
                use HidesNotes;
            },
            'toArray()' => new class extends Order {
                public function toArray(): array
                {
                    return ['id' => $this->id];
                }
            },
            'toJson()' => new class extends Order {
                public function toJson($options = 0): string
                {
                    return '{}';
                }
            },
            'jsonSerialize()' => new class extends Order {
                public function jsonSerialize(): mixed
                {
                    return ['id' => $this->id];
                }
            },
            'getCasts()' => new class extends Order {
                public function getCasts(): array
                {
                    return ['notes' => Mask::class];
                }
            },
            'getMutatedAttributes()' => new class extends Order {
                public function getMutatedAttributes(): array
                {
                    return ['notes'];
                }
            },
            'addDateAttributesToArray()' => new class extends Order {
                protected function addDateAttributesToArray(array $attributes): array
                {
                    return ['id' => 7];
                }
            },
            'mutateAttributeForArray()' => new class extends Order {
                protected function mutateAttributeForArray($key, $value): mixed
                {
                    return '***';
                }
            },
            '__debugInfo()' => new class extends Order {
                public function __debugInfo(): array
                {
                    return ['id' => $this->id];
                }
            },
            // The name of this class starts with "Illuminate\".
            'toArray() in a class with no name' => new class extends EloquentModel {
                public function toArray(): array
                {
                    return ['id' => $this->id];
                }
            },
        ];
        foreach ($models as $name => $model) {
            yield 'a model with its own ' . $name => [$model->setRawAttributes($row)];
        }
        yield 'a collection with its own jsonSerialize()' => [self::ownCollection($row)];
        yield 'a collection with its own toArray()' => [new class ($row) extends Collection {
            public function toArray(): array
            {
                return [];
            }
        }];
        yield 'a collection with its own all()' => [new class ($row) extends Collection {
            public function all(): array
            {
                return [];
            }
        }];
        yield 'a list of the app' => [new class ($row) implements \IteratorAggregate, \JsonSerializable {
            public function __construct(private readonly array $items) {}

            public function getIterator(): \Traversable
            {
                return new \ArrayIterator($this->items);
            }

            public function jsonSerialize(): array
            {
                return [];
            }
        }];
        yield 'an Arrayable object' => [new class implements Arrayable {
            public string $notes = 'private';

            public function toArray(): array
            {
                AppObject::$calls[] = __FUNCTION__;

                return [];
            }
        }];
        yield 'a Jsonable object' => [new class implements Jsonable {
            public string $notes = 'private';

            public function toJson($options = 0): string
            {
                AppObject::$calls[] = __FUNCTION__;

                return '{}';
            }
        }];
        yield 'an Arrayable list of the app' => [new class ($row) implements Arrayable, \IteratorAggregate {
            public function __construct(protected array $items) {}

            public function getIterator(): \Traversable
            {
                return new \ArrayIterator($this->items);
            }

            public function toArray(): array
            {
                return [];
            }
        }];
        yield 'a Jsonable list of the app' => [new class ($row) implements \IteratorAggregate, Jsonable {
            public function __construct(protected array $items) {}

            public function getIterator(): \Traversable
            {
                return new \ArrayIterator($this->items);
            }

            public function toJson($options = 0): string
            {
                return '{}';
            }
        }];
        yield 'an object with its own __debugInfo()' => [new class {
            public string $notes = 'private';

            public function __debugInfo(): array
            {
                return [];
            }
        }];
    }

    #[DataProvider('privateObjects')]
    public function test_an_object_that_hides_data_with_its_own_code_gives_its_class_name(object $object): void
    {
        $name = '[' . Serializer::className($object) . ']';

        self::assertSame($name, Serializer::value($object));
        self::assertSame([$name, $name], Serializer::value(new Collection([$object, $object])));
        self::assertSame([$name], Serializer::value(new Paginator([$object], 15)));
        self::assertSame(['__class' => 'stdClass', 'order' => $name], Serializer::value((object) ['order' => $object]));
        self::assertSame([], AppObject::$calls);
    }

    public function test_an_object_with_its_own_to_array_but_no_interface_gives_its_public_properties(): void
    {
        $dto = new class {
            public int $id = 7;

            public function toArray(): array
            {
                return [];
            }
        };

        self::assertSame(['__class' => 'class@anonymous', 'id' => 7], Serializer::value($dto));
    }

    public function test_an_object_of_php_with_debug_info_gives_its_public_properties(): void
    {
        $list = new class extends \ArrayObject {
            public string $name = 'x';
        };

        self::assertSame(['__class' => 'ArrayObject@anonymous', 'name' => 'x'], Serializer::value($list));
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
                AppObject::$calls[] = __FUNCTION__;

                return 'the code of the app';
            }
        };
        $broken = Str::of('x');
        (new \ReflectionProperty(LaravelStringable::class, 'value'))->setValue($broken, new \stdClass());

        self::assertSame(['[' . LaravelStringable::class . '@anonymous]', '[' . LaravelStringable::class . ']'], Serializer::value([$subclass, $broken]));
        self::assertSame([], AppObject::$calls);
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
        $value = Serializer::value(new Collection(range(1, 3000)));

        self::assertIsArray($value);
        self::assertCount(Serializer::MAX_KEYS + 1, $value);
        self::assertSame('[2900 more items]', $value[Serializer::MAX_KEYS]);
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
            'id' => $id, 'model' => Order::of(['id' => 7]), 'list' => new Paginator([1], 15), 'broken' => $broken,
        ]);
        $client->flush();

        self::assertSame(
            'Order id-7 of [' . Order::class . '] in [' . Paginator::class . '], [Stringable@anonymous]',
            $transport->events()[0]['message']['formatted'],
        );
        self::assertSame([], AppObject::$calls);
    }

    public function test_an_exception_in_a_placeholder_gives_no_stack_trace(): void
    {
        $transport = new MemoryTransport();
        $client = new Client(new Options(['transport' => $transport]));
        $client->captureMessage('Import failed: {e}', params: ['e' => new \LogicException('no file', 0, new \RuntimeException('cause'))]);
        $client->flush();

        self::assertSame('Import failed: LogicException: no file', $transport->events()[0]['message']['formatted']);
    }

    /**
     * @return iterable<string, array{object, int}>
     */
    public static function largeObjects(): iterable
    {
        $names = array_fill_keys(array_map(static fn(int $n): string => 'p' . $n, range(1, 200_000)), 1);

        yield 'a stdClass' => [(object) $names, 200_000];
        yield 'a stdClass with numbers as names' => [(object) array_values($names), 200_000];
        $mixed = new #[\AllowDynamicProperties] class {
            public int $id = 7;

            protected int $hidden = 1;

            private int $secret = 2;

            public function secret(): int
            {
                return $this->secret + $this->hidden;
            }
        };
        foreach ($names as $name => $value) {
            $mixed->{$name} = $value;
        }
        yield 'an object with declared properties too' => [$mixed, 200_001];
    }

    #[DataProvider('largeObjects')]
    public function test_an_object_with_very_many_properties_costs_little_memory(object $object, int $count): void
    {
        // The first read makes the property table of the object in PHP.
        Serializer::value($object);
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $value = Serializer::value($object);

        self::assertLessThan(256 * 1024, memory_get_peak_usage() - $before);
        self::assertIsArray($value);
        self::assertCount(Serializer::MAX_KEYS + 2, $value);
        self::assertSame(sprintf('[%d more keys]', $count - Serializer::MAX_KEYS), $value['...']);
        self::assertArrayNotHasKey('hidden', $value);
    }
}
