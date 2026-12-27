# Event data

## Limits

- A value stops at depth 5, at 1,024 characters for each string and at 100 keys for each array.
- An event has 1 MiB at most. If it is larger, the SDK first removes the user fields in `user.data` and the data of integrations, and then other data.
- The breadcrumbs together have 256 KiB at most. The oldest ones go away first.
- The SDK drops a capture inside `before_send`, an event processor or the logger of the SDK.

## Frames

- When a handler turns a PHP warning into an `ErrorException`, the first frame is the place of the warning.
- A fatal error has one frame. With PHP 8.5 and later, it has the full stack, but not when the memory limit is the cause.
- The path in the name of a closure is relative to the project root.

## Objects

The SDK reads the data that an object already has in memory. It calls no method, runs no query and does not move an iterator.

| Object | What the event has |
|---|---|
| An Eloquent model | Its attributes, as the database has them, with the rules of `$hidden` and `$visible`. No relation. In a field of the user, and in a log line of `mothtrap-laravel`, only its class name and its key. |
| A Laravel collection or paginator | Its first 100 items |
| A model, a collection or a paginator that hides data with its own code (see below) | The class name |
| A `LazyCollection`, a generator or a cursor | The class name |
| A UUID or ULID object of `ramsey/uuid` or `symfony/uid`, and a Laravel `Stringable` | Its text. A subclass in your app gives the class name. |
| Another object with `JsonSerializable`, `Arrayable` or `Jsonable`, for example a DTO, a `JsonResource` or a `Fluent` | The class name |
| An object of a class with its own `__debugInfo()` | The class name |
| A date | The date in RFC 3339 |
| An enum | Its value, or its name when it has no value |
| An exception | Its class and its message |
| Any other object | Its first 100 public properties, with no property that has a `get` hook |

If a message has a placeholder such as `{id}`, the SDK calls `__toString()` of the object for `{id}`. It does not do this for a model, a collection or a paginator.

### Attributes of a model

If your app can change or hide a value, the event has a marker:

| Marker | The attribute has |
|---|---|
| `[Accessor]` | A method `getNameAttribute()`, or a method with the return type `Attribute` |
| `[Cast]` | A cast class, or an enum that the app did not load yet |
| `[Encrypted]` | An `encrypted` cast, `AsEncryptedCollection` or `AsEncryptedArrayObject` |

Another cast, for example `array` or `datetime`, gives the value of the database. To send the value of an accessor, put it in the data, for example `['total' => $order->total]`.

### Classes that hide data

If your class, its parent or a trait has its own version of one of these methods, the event has only the class name:

- Model: `getHidden()`, `getVisible()`, `getAttributes()`, `getArrayableAttributes()`, `getArrayableItems()`, `attributesToArray()`, `toArray()`, `toJson()`, `jsonSerialize()`, `getCasts()`, `getMutatedAttributes()`, `castAttribute()`, `mutateAttribute()`, `mutateAttributeForArray()`, `addDateAttributesToArray()`, `addCastAttributesToArray()` or `addMutatedAttributesToArray()`.
- Collection or paginator: `all()`, `toArray()`, `toJson()` or `jsonSerialize()`.

This rule also applies to the classes of other packages.
