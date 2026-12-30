# Garden Schema

[![Packagist Version](https://img.shields.io/packagist/v/vanilla/garden-schema.svg?style=flat)](https://packagist.org/packages/vanilla/garden-schema)
![MIT License](https://img.shields.io/packagist/l/vanilla/garden-schema.svg?style=flat)
[![CLA](https://cla-assistant.io/readme/badge/vanilla/garden-schema)](https://cla-assistant.io/vanilla/garden-schema)

The Garden Schema is a simple data validation and cleaning library based on [OpenAPI 3.0 Schema](https://github.com/OAI/OpenAPI-Specification/blob/master/versions/3.0.0.md#schemaObject).

## Features

- Define the data structures of PHP arrays of any depth, and validate them.

- Validated data is cleaned and coerced into appropriate types.

- The schema defines a whitelist of allowed data and strips out all extraneous data.

- The **Schema** class understands a subset of data in [OpenAPI Schema](https://github.com/OAI/OpenAPI-Specification/blob/master/versions/3.0.0.md#schemaObject) format. We will add more support for the built-in JSON schema validation as time goes on.

- Developers can use a shorter schema format in order to define schemas in code rapidly. We built this class to be as easy to use as possible. Avoid developer groans as they lock down their data.

- **Entity classes** with automatic schema generation from PHP properties, supporting nested entities, enums, and date-times.

- **Schema variants** for generating different schemas from a single Entity (Full, Fragment, Mutable, Create) to support common API patterns.

- Add custom validator callbacks to support practically any validation scenario.

- Override the validation class in order to customize the way errors are displayed for your own application.

## Uses

Garden Schema is meant to be a generic wrapper for data validation. It should be valuable when you want to bullet-proof your code against user-submitted data. Here are some example uses:

- Check the data being submitted to your API endpoints. Define the schema at the beginning of your endpoint and validate the data before doing anything else. In this way you can be sure that you are using clean data and avoid a bunch of spaghetti checks later in your code. This was the original reason why we developed the Garden Schema.

- Clean user input. The Schema object will cast data to appropriate types and gracefully handle common use-cases (ex. converting the string "true" to true for booleans). This allows you to use more "===" checks in your code which helps avoid bugs in the longer term.

- Validate data before passing it to the database in order to present human-readable errors rather than cryptic database generated errors.

- Clean output before returning it. A lot of database drivers return data as strings even though it's defined as different types. The Schema will clean the data appropriately which is especially important for consumption by the non-PHP world.

## Basic Usage

To validate data you first create an instance of the **Schema** class and then call its **validate()** method.

```php
namespace Garden\Schema;

$schema = Schema::parse([...]);
try {
    $valid = $schema->validate($data);
} catch (ValidationException $ex) {
    ...
}
```

In the above example a **Schema** object is created with the schema definition passed to its constructor (more on that later). Data to be validated can then be passed to the **validate()** method. If the data is okay then a clean version is returned, otherwise a **ValidationException** is thrown.

## Defining Schemas

The **Schema** class is instantiated with an array defining the schema. The array can be in [OpenAPI 3.0 Schema](https://github.com/OAI/OpenAPI-Specification/blob/master/versions/3.0.0.md#schemaObject) format or it can be in custom short format. It is recommended you define your schemas in the OpenAPI format, but the short format is good for those wanting to write quick prototypes. The short format will be described in this section.

By default the schema is an array where each element of the array defines an object property. By "object" we mean javascript object or PHP array with string keys. There are several ways a property can be defined:

```php
[
    '<property>', // basic property, can be any type
    '<property>?', // optional property
    '<property>:<type>?', // optional property with specific type

    '<property>:<type>?' => 'Description', // optional, typed property with description
    '<property>?' => ['type' => '<type'>, 'description' => '...'], // longer format

    '<property>:o' => [ // object property with nested schema
        '<property>:<type>' => '...',
        ...
    ],
    '<property>:a' => '<type>', // array property with element type
    '<property>:a' => [ // array property with object element type
        '<property>:<type>' => '...',
        ...
    ]
]
 ```

You can quickly define an object schema by giving just as much information as you need. You can create a schema that is nested as deeply as you want in order to validate very complex data. This short schema is converted into a JSON schema compatible array internally and you can see this array with the **jsonSerialize()** method.

We provide first-class support for descriptions because we believe in writing readable code right off the bat. If you don't like this you can just leave the descriptions out and they will be left empty in the schema.

### Types and Short Types

The **Schema** class supports the following types. Each type has one or more aliases. You can use an alias for brevity when defining a schema in code and it gets converted to the proper type internally, including when used in errors.

Type        | Aliases       | Notes |
----        | -------       | ----- |
boolean     | b, bool       |
string      | s, str, dt    | The "dt" alias adds a format of "date-time" and validates to `DateTimeInterface` instances |
integer     | i, int, ts    | The "ts" alias adds a format of "timestamp" and will convert date strings into integer timestamps on validation. |
number      | f, float      |
array       | a             |
object      | o             |

### Arrays and Objects

The array and object types are a bit special as they contain several elements rather than a single value. Because of this you can define the type of data that should be in those properties. Here are some examples:

```php
$schema = Schema::parse([
    'items:a', // array of any type
    'tags:a' => 's', // array of strings

    'attributes:o', // object of any type
    'user:o' => [ // an object with specific properties
        'name:s',
        'email:s?'
    ]
]);
```

### Re-usable schemas

Schemas can be nested and composed.

```php
$userSchema = Schema::parse([
    'name:s',
    'email:s?'
]);

$recordSchema = Schema::parse([
    "uuid:s",
    "body:s",
    // User schema is required here.
    "user" => $userSchema,
]);

$recordSchema = Schema::parse([
    "uuid:s",
    "body:s",
    // User schema is optional here.
    "user?" => $userSchema,
]);

$recordSchema = Schema::parse([
    "uuid:s",
    "body:s",
    // Array of user schema objects.
    "users:a" => $userSchema,
]);
```

### Enum Values

You use a PHP `\BackedEnum` for validation.

```php
enum MyEnum: string {
    One: 'one',
    Two: 'two',
    Three: 'three',
}

// Shorthand
$schema = Schema::parse([
    "numberField" => MyEnum::class,
]);

// Long form
$schema = Schema::parse([
    "numberField" => [
        'type' => 'string',
        "enumClassName" => MyEnum::class,
    ],
]);

$value = $schema->validate(["numberField" => 'one']);
$value['numberField']; // MyEnum::One
```

### Entity Classes

Entity classes allow you to define strongly-typed data objects that automatically generate schemas from their properties using reflection. Validated data is cast into entity instances.

#### Defining an Entity

Create a class extending `Garden\Schema\Entity` with public properties:

```php
use Garden\Schema\Entity;

class User extends Entity {
    public string $name;
    public string $email;
    public int $age;
    public ?string $bio = null;  // Optional, nullable with default
}
```

#### Using Entities

Use `Entity::getSchema()` to get the generated schema, or `Entity::from()` to validate and create an instance:

```php
// Get the schema
$schema = User::getSchema();

// Validate and create an entity
$user = User::from([
    'name' => 'John',
    'email' => 'john@example.com',
    'age' => 30,
]);

$user->name; // 'John'
$user->age;  // 30 (integer)
```

If you pass an existing entity instance to `from()`, it returns that instance without re-validating:

```php
$user = User::from(['name' => 'John', 'email' => 'john@example.com', 'age' => 30]);
$same = User::from($user); // Returns $user, no validation
```

> **Note:** When an existing entity is passed, it is assumed to already be valid. If you've manually modified properties to invalid values, those won't be caught. Use `Entity::from($entity->toArray())` if you need to re-validate a modified entity.

#### Property Type Mapping

Entity properties are mapped to schema types as follows:

| PHP Type | Schema Type |
| -------- | ----------- |
| `string` | `string` |
| `int` | `integer` |
| `float` | `number` |
| `bool` | `boolean` |
| `array` | `array` |
| `ArrayObject` | `object` |
| `DateTimeImmutable` | `string` with `format: date-time` |
| `UuidInterface` | `string` with `format: uuid` |
| `BackedEnum` subclass | `string` or `integer` with `enumClassName` |
| `Entity` subclass | Nested object schema with `entityClassName` |
| Untyped | No type validation (accepts any value) |

Properties with nullable types (`?string`) or default values are optional. All other typed properties are required.

#### The PropertySchema Attribute

Use `#[PropertySchema]` to customize property schemas. The provided schema array is merged with the auto-generated schema from the property's type, allowing you to add constraints while preserving type inference:

```php
use Garden\Schema\Entity;
use Garden\Schema\PropertySchema;

class Article extends Entity {
    public string $title;

    // Add constraints to auto-generated string type
    #[PropertySchema(['minLength' => 10, 'maxLength' => 5000])]
    public string $body;

    // Add items constraint to auto-generated array type
    #[PropertySchema(['items' => ['type' => 'string']])]
    public array $tags;

    // Multiple constraints
    #[PropertySchema(['items' => ['type' => 'string'], 'minItems' => 1])]
    public array $categories;
}
```

#### Helper Attributes

Garden Schema provides several helper attributes that extend `PropertySchema` for common constraints:

| Attribute | Description |
| --------- | ----------- |
| `#[Required]` | Marks a nullable property as required (must be explicitly provided) |
| `#[MinLength(n)]` | Sets minimum string length |
| `#[MaxLength(n)]` | Sets maximum string length |
| `#[MinItems(n)]` | Sets minimum array item count |

##### The Required Attribute

Use `#[Required]` to mark a nullable property as required. This is useful when you have a property that accepts `null` as a valid value, but must always be explicitly provided:

```php
use Garden\Schema\Entity;
use Garden\Schema\Required;

class User extends Entity {
    public string $name;

    // Nullable but required - consumers must explicitly provide a value (including null)
    #[Required]
    public ?string $nickname;

    // Nullable and optional - can be omitted entirely (defaults to null)
    public ?string $bio = null;
}

// This throws ValidationException - nickname is required
User::from(['name' => 'John']);

// This works - nickname is explicitly null
User::from(['name' => 'John', 'nickname' => null]);

// This works - nickname has a value
User::from(['name' => 'John', 'nickname' => 'Johnny']);
```

#### The PropertyAltNames Attribute

Use `#[PropertyAltNames]` to specify alternative property names that map to a property. This is useful for handling legacy field names, API versioning, or data from different sources:

```php
use Garden\Schema\Entity;
use Garden\Schema\PropertyAltNames;

class User extends Entity {
    // Single alt name - primaryAltName is inferred
    #[PropertyAltNames('user_name')]
    public string $name;

    // Multiple alt names - primaryAltName is required
    #[PropertyAltNames(['e-mail', 'emailAddress'], primaryAltName: 'e-mail')]
    public ?string $email = null;
}

// All of these work:
$user1 = User::from(['name' => 'John']);           // Main property name
$user2 = User::from(['user_name' => 'John']);      // Alt name

// Main property name takes precedence
$user3 = User::from(['name' => 'Main', 'user_name' => 'Alt']);
$user3->name; // 'Main'
```

When multiple alt names are provided, you must specify the `primaryAltName` parameter. This determines which alt name is used when serializing back via `toArray(form: EntityFieldFormat::PrimaryAltName)`.

##### Dot Notation for Nested Values

When `useDotNotation` is enabled (the default), alt names containing dots are treated as nested paths:

```php
use Garden\Schema\Entity;
use Garden\Schema\PropertyAltNames;

class Config extends Entity {
    #[PropertyAltNames(
        ['settings.displayName', 'meta.name', 'name'],
        primaryAltName: 'settings.displayName'
    )]
    public string $displayName;
}

// All of these work:
$config1 = Config::from(['displayName' => 'Direct']);
$config2 = Config::from(['settings' => ['displayName' => 'Nested']]);
$config3 = Config::from(['meta' => ['name' => 'Deep Nested']]);
$config4 = Config::from(['name' => 'Fallback']);

// Disable dot notation if you need literal dots in property names
class LiteralDots extends Entity {
    #[PropertyAltNames(['some.literal.key'], useDotNotation: false)]
    public string $value;
}
```

##### Serializing Back to Alt Names

Use `toArray(form: EntityFieldFormat::PrimaryAltName)` to serialize an entity back using the alternative property names. This is useful when you need to round-trip data that was originally in an alternative format:

```php
use Garden\Schema\EntityFieldFormat;

$entity = User::from(['user_name' => 'John', 'e-mail' => 'john@example.com']);

// Regular toArray() uses main property names (canonical)
$array = $entity->toArray();
// ['name' => 'John', 'email' => 'john@example.com']

// toArray with PrimaryAltName format uses the primary alt names
$altArray = $entity->toArray(form: EntityFieldFormat::PrimaryAltName);
// ['user_name' => 'John', 'e-mail' => 'john@example.com']

// With dot notation, creates nested structures
$config = Config::from(['displayName' => 'Test']);
$altArray = $config->toArray(form: EntityFieldFormat::PrimaryAltName);
// ['settings' => ['displayName' => 'Test']]
```

Using `EntityFieldFormat::PrimaryAltName` also reverses `MapSubProperties` mappings, extracting nested values back to their original locations:

```php
$article = Article::from([
    'postID' => 1,
    'title' => 'Hello',
    'authorID' => 123,
    'authorName' => 'John',
]);

// toArray() includes the constructed nested property
$array = $article->toArray();
// ['postID' => 1, 'title' => 'Hello', 'author' => ['authorID' => 123, 'authorName' => 'John']]

// PrimaryAltName format extracts back to original flat structure
$altArray = $article->toArray(form: EntityFieldFormat::PrimaryAltName);
// ['postID' => 1, 'title' => 'Hello', 'authorID' => 123, 'authorName' => 'John']
```

##### Converting Field Names Programmatically

Use `convertFieldName()` and `convertFieldNames()` to convert between canonical property names and their primary alt names without creating or serializing an entity. These methods use a statically cached field name map built from `PropertyAltNames` attributes, so they are efficient for repeated use.

The `EntityFieldFormat` enum specifies the target format:

- **`Canonical`**: The PHP property name as declared on the Entity class.
- **`PrimaryAltName`**: The primary alternative name from the `PropertyAltNames` attribute.

```php
use Garden\Schema\EntityFieldFormat;

// Convert a single field name
User::convertFieldName('name', EntityFieldFormat::PrimaryAltName);  // 'user_name'
User::convertFieldName('user_name', EntityFieldFormat::Canonical);  // 'name'

// Fields without alt names are returned unchanged
User::convertFieldName('age', EntityFieldFormat::PrimaryAltName);   // 'age'

// Convert multiple field names at once
User::convertFieldNames(
    ['name', 'email', 'age'],
    EntityFieldFormat::PrimaryAltName
);
// ['user_name', 'e-mail', 'age']

// Round-trip conversion
$alt = User::convertFieldName('name', EntityFieldFormat::PrimaryAltName);  // 'user_name'
$canonical = User::convertFieldName($alt, EntityFieldFormat::Canonical);   // 'name'
```

Dot-notation alt names are also supported:

```php
Config::convertFieldName('displayName', EntityFieldFormat::PrimaryAltName);
// 'attributes.displayName'

Config::convertFieldName('attributes.displayName', EntityFieldFormat::Canonical);
// 'displayName'
```

This is useful for translating field names in contexts such as database queries, sorting parameters, or API filters where you need to map between internal property names and external field names without full entity hydration.

#### The MapSubProperties Attribute

Use `#[MapSubProperties]` to construct nested entity or ArrayObject properties from data scattered across the input. This is useful when your input data has a flat structure but your entity has nested objects:

```php
use Garden\Schema\Entity;
use Garden\Schema\MapSubProperties;

class Author extends Entity {
    public int $authorID;
    public string $authorName;
    public ?string $email = null;
    public ?string $bio = null;
}

class Article extends Entity {
    public int $articleID;
    public string $title;

    #[MapSubProperties(
        keys: ['authorID', 'authorName'],
        mapping: ['metadata.authorEmail' => 'email', 'metadata.authorBio' => 'bio']
    )]
    public Author $author;
}

// Input with flat structure and nested metadata:
$article = Article::from([
    'articleID' => 1,
    'title' => 'My Article',
    'authorID' => 123,
    'authorName' => 'John Doe',
    'metadata' => [
        'authorEmail' => 'john@example.com',
        'authorBio' => 'A prolific writer',
    ],
]);

// The author property is automatically populated:
$article->author->authorID;   // 123
$article->author->authorName; // 'John Doe'
$article->author->email;      // 'john@example.com'
$article->author->bio;        // 'A prolific writer'
```

The attribute has two parameters:

- **`keys`**: An array of property names to copy from the root data into the target property. These can use dot notation for nested source paths (e.g., `'user.id'` copies from `$data['user']['id']`).

- **`mapping`**: An associative array mapping source paths to target paths. Both source and target support dot notation:
  - Source path: Where to read the value from in the input data
  - Target path: Where to write the value in the nested property

```php
#[MapSubProperties(
    keys: ['user.id', 'user.name'],           // Copy nested source to same path in target
    mapping: [
        'profile.avatar' => 'image.url',       // Remap nested source to different target path
        'settings.theme' => 'preferences.theme'
    ]
)]
public \ArrayObject $userData;
```

**Key behaviors:**

1. **Values are copied, not moved**: The original data remains in place; values are copied into the nested structure.

2. **Missing paths are silently skipped**: If a source path doesn't exist, that mapping is simply skipped without error.

3. **Additive behavior**: If the target property already has data, new values are merged in rather than replacing the entire structure.

4. **Applied before validation**: The mapping happens as a filter before schema validation, so the constructed nested object is then validated against its schema.

#### The ExcludeFromSchema Attribute

Use `#[ExcludeFromSchema]` to exclude a property from schema generation and validation. This is useful for computed properties, caches, or internal state that shouldn't be part of the data model:

```php
use Garden\Schema\Entity;
use Garden\Schema\ExcludeFromSchema;

class Article extends Entity {
    public string $title;
    public string $body;

    #[ExcludeFromSchema]
    public string $slug = '';  // Computed from title

    #[ExcludeFromSchema]
    public ?array $cache = null;  // Internal cache
}

$article = Article::from([
    'title' => 'Hello World',
    'body' => 'Content here',
    'slug' => 'ignored',  // This is ignored during validation
]);

$article->title; // 'Hello World'
$article->slug;  // '' (default value, input was ignored)

// Excluded properties can still be set directly
$article->slug = 'hello-world';
$article->cache = ['rendered' => '<p>Content here</p>'];

// Excluded properties are not included in toArray() or JSON output
$array = $article->toArray(); // ['title' => 'Hello World', 'body' => 'Content here']
```

#### Schema Variants

Entities support multiple schema variants for different API use cases. This allows a single Entity class to generate different schemas depending on the context:

| Variant | Use Case |
| ------- | -------- |
| `Full` | Complete entity with all properties (default). Used for single-item GET responses. |
| `Fragment` | Reduced version for lists. Omits large strings and detail fields. |
| `Mutable` | Fields that can be modified by consumers. Used for PATCH requests. |
| `Create` | Includes create-only fields. Used for POST requests. |
| `Internal` | For system/internal use. May include sensitive fields not exposed via API. |

Use `Entity::getSchema()` with a `SchemaVariant` parameter to get different variants:

```php
use Garden\Schema\SchemaVariant;

// Get different schema variants
$fullSchema     = Article::getSchema();                       // Default: Full
$fullSchema     = Article::getSchema(SchemaVariant::Full);    // Explicit Full
$fragmentSchema = Article::getSchema(SchemaVariant::Fragment);
$mutableSchema  = Article::getSchema(SchemaVariant::Mutable);
$createSchema   = Article::getSchema(SchemaVariant::Create);
$internalSchema = Article::getSchema(SchemaVariant::Internal);
```

By default, all properties are included in all variants. Use attributes to customize which properties appear in each variant.

#### The ExcludeFromVariant Attribute

Use `#[ExcludeFromVariant]` to exclude a property from specific schema variants:

```php
use Garden\Schema\Entity;
use Garden\Schema\ExcludeFromVariant;
use Garden\Schema\SchemaVariant;

class Article extends Entity {
    public int $id;
    public string $title;

    // Exclude from Fragment (too large for list responses)
    #[ExcludeFromVariant(SchemaVariant::Fragment)]
    public string $body;

    // Exclude from Mutable (system-managed, not user-editable)
    #[ExcludeFromVariant(SchemaVariant::Mutable)]
    public \DateTimeImmutable $createdAt;

    #[ExcludeFromVariant(SchemaVariant::Mutable)]
    public \DateTimeImmutable $updatedAt;

    // Exclude from multiple variants
    #[ExcludeFromVariant(SchemaVariant::Fragment, SchemaVariant::Mutable)]
    public string $internalNotes;
}

// Fragment schema won't include body or internalNotes
$fragmentSchema = Article::getSchema(SchemaVariant::Fragment);

// Mutable schema won't include createdAt, updatedAt, or internalNotes
$mutableSchema = Article::getSchema(SchemaVariant::Mutable);
```

The attribute is repeatable, so you can also use multiple attributes:

```php
#[ExcludeFromVariant(SchemaVariant::Fragment)]
#[ExcludeFromVariant(SchemaVariant::Mutable)]
public string $internalNotes;
```

#### The IncludeOnlyInVariant Attribute

Use `#[IncludeOnlyInVariant]` to include a property only in specific variants. Properties with this attribute are excluded from all other variants (including `Full` unless specified):

```php
use Garden\Schema\Entity;
use Garden\Schema\IncludeOnlyInVariant;
use Garden\Schema\SchemaVariant;

class User extends Entity {
    public int $id;
    public string $username;
    public string $email;

    // Only include in Create schema (for initial user setup)
    #[IncludeOnlyInVariant(SchemaVariant::Create)]
    public ?string $initialPassword;

    // Include in both Create and Full schemas
    #[IncludeOnlyInVariant(SchemaVariant::Create, SchemaVariant::Full)]
    public ?string $inviteCode;
}

// Create schema includes initialPassword and inviteCode
$createSchema = User::getSchema(SchemaVariant::Create);

// Full schema includes inviteCode but NOT initialPassword
$fullSchema = User::getSchema(SchemaVariant::Full);

// Fragment and Mutable schemas include neither
$fragmentSchema = User::getSchema(SchemaVariant::Fragment);
```

> **Note:** If both `#[IncludeOnlyInVariant]` and `#[ExcludeFromVariant]` are present on the same property, `#[IncludeOnlyInVariant]` takes precedence.

#### Schema Variant Caching

Each schema variant is cached separately using the `EntitySchemaCache` utility class. You can invalidate caches at different levels:

```php
use Garden\Schema\Entity;
use Garden\Schema\SchemaVariant;

// Invalidate a specific variant for a class
Entity::invalidateSchemaCache(Article::class, SchemaVariant::Full);

// Invalidate all variants for a class
Entity::invalidateSchemaCache(Article::class);

// Invalidate all cached schemas globally
Entity::invalidateSchemaCache();
```

##### Using EntitySchemaCache Directly

The `EntitySchemaCache` class provides low-level cache management and can be used directly for advanced scenarios:

```php
use Garden\Schema\EntitySchemaCache;
use Garden\Schema\Schema;
use Garden\Schema\SchemaVariant;

// Check if a schema is cached
if (EntitySchemaCache::has(Article::class, SchemaVariant::Full)) {
    $schema = EntitySchemaCache::get(Article::class, SchemaVariant::Full);
}

// Get or create a schema with a factory function
$schema = EntitySchemaCache::getOrCreate(
    MyEntity::class,
    SchemaVariant::Full,
    function () {
        // Build and return the schema
        return new Schema([
            'type' => 'object',
            'properties' => [...],
        ]);
    }
);

// Invalidate specific cache entries
EntitySchemaCache::invalidate(Article::class, SchemaVariant::Full);
EntitySchemaCache::invalidate(Article::class); // All variants for class
EntitySchemaCache::invalidateAll(); // Everything

// Debugging helpers
$count = EntitySchemaCache::count();
$all = EntitySchemaCache::getAll();
```

The cache automatically detects circular references during schema building and throws a `RuntimeException` if detected.

#### Compiled Schemas

Object schemas are compiled the first time they validate something, and entity schemas are compiled again for `toArray()`. This happens automatically, for entities and plain schemas alike, and a schema that is changed afterwards is recompiled when it is next used.

- Adding filters or validators doesn't recompile anything, and neither does cloning a schema. A property with its own callback is validated the regular, slower way. The other properties aren't affected.
- Unconstrained scalars, string lengths, dates and backed enums are the fastest. Properties with other constraints, such as `pattern` or `minimum`, are validated the regular way.
- Objects are not compiled if they allow `additionalProperties`, have a property that is a `$ref`, or use one of the `VALIDATE_EXTRA_PROPERTY_*` flags. Neither are subclasses of `Schema`, because they can override how values are validated.

Run `php benchmarks/entities.php` to measure the effect of a change.

#### Custom Variant Enums

You can define your own variant enums instead of using `SchemaVariant`. This is useful when you need domain-specific variants:

```php
// Define a custom variant enum
enum AccessLevel: string {
    case Public = 'public';
    case Admin = 'admin';
    case Internal = 'internal';
}

use Garden\Schema\Entity;
use Garden\Schema\ExcludeFromVariant;
use Garden\Schema\IncludeOnlyInVariant;

class User extends Entity {
    public int $id;
    public string $name;

    // Only visible to admins and internal
    #[ExcludeFromVariant(AccessLevel::Public)]
    public string $adminNotes = '';

    // Only visible internally
    #[IncludeOnlyInVariant(AccessLevel::Internal)]
    public string $internalSecret = '';
}

// Use custom variants with getSchema()
$publicSchema   = User::getSchema(AccessLevel::Public);
$adminSchema    = User::getSchema(AccessLevel::Admin);
$internalSchema = User::getSchema(AccessLevel::Internal);
```

Custom variants are cached separately and can be mixed with `SchemaVariant` on the same entity.

#### Serialization Variants

You can control which properties are included when converting an entity to an array or JSON by using serialization variants:

```php
$user = User::from([...]);
$user->adminNotes = 'Secret note';

// Serialize with a specific variant - only includes properties in that variant
$publicArray = $user->toArray(AccessLevel::Public);  // Won't include adminNotes

// Set a persistent serialization variant for the entity
$user->setSerializationVariant(AccessLevel::Public);

// Now toArray() and json_encode() will use the set variant
$array = $user->toArray();        // Uses AccessLevel::Public
$json = json_encode($user);       // Uses AccessLevel::Public

// Get the current serialization variant
$variant = $user->getSerializationVariant();  // AccessLevel::Public

// Clear the serialization variant (reverts to full schema)
$user->setSerializationVariant(null);

// Explicit variant in toArray() overrides the set serialization variant
$adminArray = $user->toArray(AccessLevel::Admin);  // Uses Admin regardless of set variant
```

The serialization variant is propagated to nested entities during serialization:

```php
class Article extends Entity {
    public int $id;
    public User $author;

    #[ExcludeFromVariant(AccessLevel::Public)]
    public string $editorNotes = '';
}

$article = Article::from([...]);
$article->author->adminNotes = 'Author admin note';
$article->editorNotes = 'Editor note';

// Both Article and nested User will use Public variant
$publicArray = $article->toArray(AccessLevel::Public);
// $publicArray won't include editorNotes or author.adminNotes
```

#### The NestedVariant Attribute

By default, when serializing an entity, nested entities inherit the same variant as their parent. Use `#[NestedVariant]` to specify a different variant for a specific nested entity property:

```php
use Garden\Schema\Entity;
use Garden\Schema\ExcludeFromVariant;
use Garden\Schema\NestedVariant;
use Garden\Schema\SchemaVariant;

class Author extends Entity {
    public int $id;
    public string $name;
    public string $email;

    #[ExcludeFromVariant(SchemaVariant::Fragment)]
    public string $bio = '';  // Only in Full variant
}

class Article extends Entity {
    public int $id;
    public string $title;

    #[ExcludeFromVariant(SchemaVariant::Fragment)]
    public string $body = '';

    // Author is always serialized as Fragment, even when Article is Full
    #[NestedVariant(SchemaVariant::Fragment)]
    public ?Author $author = null;
}

$article = Article::from([
    'id' => 1,
    'title' => 'Hello World',
    'body' => 'Full content...',
    'author' => [
        'id' => 10,
        'name' => 'John Doe',
        'email' => 'john@example.com',
        'bio' => 'Author biography...',
    ],
]);

// Serialize article as Full
$array = $article->toArray(SchemaVariant::Full);
// Article has body (Full), but author does NOT have bio (Fragment)
// $array = [
//     'id' => 1,
//     'title' => 'Hello World',
//     'body' => 'Full content...',
//     'author' => [
//         'id' => 10,
//         'name' => 'John Doe',
//         'email' => 'john@example.com',
//         // bio is excluded - author uses Fragment variant
//     ],
// ]
```

This is useful for:
- **Preventing deeply nested expansions**: When a parent entity is Full, you may want related entities to be Fragments to avoid large payloads
- **List responses with embedded references**: Include minimal information about related entities
- **Consistent API responses**: Ensure nested entities always use a specific representation

The `#[NestedVariant]` attribute also affects schema generation. When generating the parent's schema, the nested entity's schema will use the specified variant:

```php
$schema = Article::getSchema(SchemaVariant::Full);
// The 'author' property in the schema will use Fragment schema (no bio property)
```

Arrays of entities also respect `#[NestedVariant]`:

```php
class Article extends Entity {
    public int $id;

    #[NestedVariant(SchemaVariant::Fragment)]
    #[PropertySchema(['items' => ['entityClassName' => Author::class]])]
    public array $contributors = [];
}

// All contributors will be serialized as Fragment
$array = $article->toArray(SchemaVariant::Full);
```

#### Nested Entities

Entities can reference other entities. Nested data is automatically validated and cast:

```php
class Address extends Entity {
    public string $street;
    public string $city;
}

class Person extends Entity {
    public string $name;
    public Address $address;
    public ?Address $workAddress = null;
}

$person = Person::from([
    'name' => 'Jane',
    'address' => ['street' => '123 Main St', 'city' => 'Springfield'],
]);

$person->address; // Address instance
$person->address->city; // 'Springfield'
```

#### Default Values for Nested Entities

PHP doesn't allow default values for properties that require class instantiation. To provide default values for nested entity properties, implement the `EntityDefaultInterface`:

```php
use Garden\Schema\Entity;
use Garden\Schema\EntityDefaultInterface;

class Metadata extends Entity implements EntityDefaultInterface {
    public string $version;
    public bool $draft;

    public static function default(): static {
        $instance = new static();
        $instance->version = '1.0';
        $instance->draft = true;
        return $instance;
    }
}

class Article extends Entity {
    public string $title;
    public Metadata $metadata;        // Gets default when not provided
    public ?Metadata $extraMeta;      // Also gets default when not provided
}
```

When a property's type implements `EntityDefaultInterface`:

1. **Schema includes the default**: The generated schema will have a `default` key with the serialized default values, useful for OpenAPI documentation.
2. **Hydration uses the default**: When `from()` or `fromValidated()` is called without that property, the default instance is used.
3. **Property is not required**: The property is automatically treated as optional in the schema.

```php
// Create without providing metadata - gets default
$article = Article::from(['title' => 'Hello World']);

$article->metadata->version; // '1.0'
$article->metadata->draft;   // true

// Explicit values override the default
$article2 = Article::from([
    'title' => 'Hello World',
    'metadata' => ['version' => '2.0', 'draft' => false],
]);

$article2->metadata->version; // '2.0'
```

**Distinguishing absent values from explicit null:**

For nullable properties, there's a distinction between not providing a value (uses default) and explicitly setting `null`:

```php
// Property absent → gets default
$article = Article::from(['title' => 'Hello']);
$article->extraMeta; // Metadata instance with defaults

// Property explicitly null → stays null
$article = Article::from(['title' => 'Hello', 'extraMeta' => null]);
$article->extraMeta; // null
```

The generated schema includes the default:

```json
{
  "properties": {
    "title": {"type": "string"},
    "metadata": {
      "type": "object",
      "default": {"version": "1.0", "draft": true},
      "properties": {...}
    }
  },
  "required": ["title"]
}
```

#### ArrayObject Properties

Properties typed as `ArrayObject` (or subclasses) are mapped to `object` in the schema. Arrays are automatically converted to `ArrayObject` instances during validation:

```php
use Garden\Schema\Entity;

class Config extends Entity {
    public string $name;
    public \ArrayObject $settings;
    public ?\ArrayObject $metadata = null;
}

$config = Config::from([
    'name' => 'app',
    'settings' => ['debug' => true, 'timeout' => 30],
]);

$config->settings; // ArrayObject instance
$config->settings['debug']; // true
$config->settings['timeout'] = 60; // Modify in place
```

`ArrayObject` instances are preserved in `toArray()` and JSON serialization to ensure empty objects serialize as `{}` (JSON object) rather than `[]` (JSON array):

```php
$config = Config::from([
    'name' => 'app',
    'settings' => [],  // Empty
]);

json_encode($config); // {"name":"app","settings":{},"metadata":null}
```

#### DateTimeImmutable Properties

Properties typed as `DateTimeImmutable` are mapped to `string` with `format: date-time` in the schema. Date-time strings are automatically converted to `DateTimeImmutable` instances, and serialized to RFC3339 format (or RFC3339_EXTENDED if milliseconds are present):

```php
use Garden\Schema\Entity;

class Event extends Entity {
    public string $title;
    public \DateTimeImmutable $startsAt;
    public ?\DateTimeImmutable $endsAt = null;
}

$event = Event::from([
    'title' => 'Meeting',
    'startsAt' => '2024-06-15T14:00:00+00:00',
]);

$event->startsAt; // DateTimeImmutable instance
$event->startsAt->format('Y-m-d'); // '2024-06-15'

// toArray() and JSON serialize to RFC3339 format
$array = $event->toArray();
$array['startsAt']; // '2024-06-15T14:00:00+00:00'

// With milliseconds, uses RFC3339_EXTENDED
$event->startsAt = new \DateTimeImmutable('2024-06-15T14:00:00.123+00:00');
$array = $event->toArray();
$array['startsAt']; // '2024-06-15T14:00:00.123+00:00'
```

#### UuidInterface Properties

Properties typed as `Ramsey\Uuid\UuidInterface` are mapped to `string` with `format: uuid` in the schema. UUID strings are automatically validated and converted to `UuidInterface` instances. Binary 16-byte UUIDs are also supported:

```php
use Garden\Schema\Entity;
use Ramsey\Uuid\UuidInterface;

class Resource extends Entity {
    public string $name;
    public UuidInterface $id;
    public ?UuidInterface $parentId = null;
}

// From UUID string
$resource = Resource::from([
    'name' => 'My Resource',
    'id' => '550e8400-e29b-41d4-a716-446655440000',
]);

$resource->id; // UuidInterface instance
$resource->id->toString(); // '550e8400-e29b-41d4-a716-446655440000'

// From binary bytes (16 bytes)
$uuid = \Ramsey\Uuid\Uuid::uuid4();
$resource2 = Resource::from([
    'name' => 'Binary Resource',
    'id' => $uuid->getBytes(),
]);
$resource2->id->toString(); // Same as $uuid->toString()

// toArray() and JSON serialize to string format
$array = $resource->toArray();
$array['id']; // '550e8400-e29b-41d4-a716-446655440000'

// Invalid UUIDs throw ValidationException
Resource::from(['name' => 'Bad', 'id' => 'not-a-uuid']); // Throws ValidationException
```

You can also use UUID format in schema definitions:

```php
$schema = Schema::parse([
    'id:s' => ['format' => 'uuid'],
]);

$valid = $schema->validate(['id' => '550e8400-e29b-41d4-a716-446655440000']);
$valid['id']; // UuidInterface instance
```

#### Using entityClassName in Schemas

You can reference entity classes directly in schema definitions, similar to `BackedEnum`:

```php
// Shorthand
$schema = Schema::parse([
    'user' => User::class,
]);

// Long form
$schema = Schema::parse([
    'user' => ['entityClassName' => User::class],
]);

// Array of entities
$schema = Schema::parse([
    'users:a' => User::class,
]);

$result = $schema->validate(['user' => ['name' => 'John', 'email' => 'j@x.com', 'age' => 25]]);
$result['user']; // User instance
```

#### Converting to Arrays and JSON

Entities implement `ArrayAccess` and `JsonSerializable`:

```php
$user = User::from(['name' => 'John', 'email' => 'john@example.com', 'age' => 30]);

// ArrayAccess for reading
$user['name']; // 'John'

// ArrayAccess for writing (bypasses validation - use with care)
$user['age'] = 31;

// Convert to array (nested entities become arrays, enums become values)
$array = $user->toArray();

// JSON serialization uses toArray()
$json = json_encode($user);

// Round-trip: array -> entity -> array produces equivalent data
$user2 = User::from($user->toArray());
```

> **Note:** Writing via `ArrayAccess` (e.g., `$user['age'] = 'not a number'`) and direct property assignment do NOT perform validation. Use `Entity::from()` for validated construction, or call `$entity->validate()` after modifications to verify the entity is valid.

#### Validating After Modifications

After modifying an entity directly, you can call `validate()` to verify it's still in a valid state:

```php
$user = User::from(['name' => 'John', 'email' => 'john@example.com', 'age' => 30]);

// Modify directly (no validation)
$user->name = 'Jane';
$user['age'] = 25;

// Validate current state - returns new validated entity or throws ValidationException
$validatedUser = $user->validate();

// Invalid modification
$user->age = 'not a number';
$user->validate(); // Throws ValidationException
```

#### Partial Updates with update()

Use `update()` to apply partial, validated updates to an existing entity. It validates the input against the `Mutable` schema variant (sparse), maps field names from alt names and sub-property mappings (just like `from()`), sets the properties on the entity, tracks which fields were updated, and validates the full entity state:

```php
use Garden\Schema\SchemaVariant;

$article = Article::from([
    'id' => 1,
    'title' => 'Original Title',
    'slug' => 'original-slug',
    'body' => 'Original body.',
    'createdAt' => '2024-01-01T00:00:00+00:00',
    'updatedAt' => '2024-01-01T00:00:00+00:00',
    'authorId' => 100,
]);

// Update only mutable fields — non-mutable fields (id, createdAt, etc.) are ignored
$article->update(['title' => 'New Title', 'body' => 'New body.']);

$article->title; // 'New Title'
$article->body;  // 'New body.'
$article->id;    // 1 (unchanged)
```

Alt names and `MapSubProperties` mappings work the same as in `from()`:

```php
// Using alt names
$user->update(['user_name' => 'Jane']); // maps to $user->name

// Using mapped sub-property keys
$post->update(['authorID' => 200, 'authorName' => 'Jane']); // maps into $post->author
```

If the update data is invalid or the resulting entity state is invalid, a `ValidationException` is thrown.

##### Retrieving Updated Fields with getUpdatedArray()

After calling `update()`, use `getUpdatedArray()` to get only the fields that were modified. This is useful for building database UPDATE statements or audit logs:

```php
$article->update(['title' => 'New Title', 'body' => 'New body.']);

// Canonical property names (default)
$article->getUpdatedArray();
// ['title' => 'New Title', 'body' => 'New body.']

// Primary alt names
$article->getUpdatedArray(EntityFieldFormat::PrimaryAltName);
// ['article_title' => 'New Title', 'article_body' => 'New body.']
```

Multiple `update()` calls accumulate tracked fields:

```php
$article->update(['title' => 'First']);
$article->update(['body' => 'Second']);

$article->getUpdatedArray();
// ['title' => 'First', 'body' => 'Second']
```

#### The EntityInterface and EntityTrait

If you have a class that already extends another class and cannot extend `Entity`, you can implement the `EntityInterface` directly. To reduce boilerplate, use the `EntityTrait` which provides default implementations for `from()`, `validate()`, `setSerializationVariant()`, and `getSerializationVariant()`.

With `EntityTrait`, you only need to implement three methods:
- `getSchema()` - Define how to build/retrieve the schema
- `fromValidated()` - Define how to hydrate the entity from validated data
- `toArray()` - Define how to serialize the entity to an array

```php
use Garden\Schema\EntityInterface;
use Garden\Schema\EntityTrait;
use Garden\Schema\Schema;
use Garden\Schema\SchemaVariant;

class MyModel extends SomeFrameworkModel implements EntityInterface {
    use EntityTrait;

    private static ?Schema $schema = null;

    public int $id;
    public string $name;

    public static function getSchema(?\BackedEnum $variant = null): Schema {
        // Implement your own schema generation or caching
        if (self::$schema === null) {
            self::$schema = new Schema([
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer'],
                    'name' => ['type' => 'string'],
                ],
                'required' => ['id', 'name'],
            ]);
        }
        return self::$schema;
    }

    public static function fromValidated(array $clean, ?\BackedEnum $variant = null): static {
        $entity = new static();
        $entity->id = $clean['id'];
        $entity->name = $clean['name'];
        return $entity;
    }

    public function toArray(?\BackedEnum $variant = null): array {
        return [
            'id' => $this->id,
            'name' => $this->name,
        ];
    }
}
```

The `EntityTrait` provides these methods automatically:
- `from()` - Validates input and calls `fromValidated()`
- `validate()` - Converts to array and re-validates
- `setSerializationVariant()` / `getSerializationVariant()` - Manages the `$serializationVariant` property

Classes implementing `EntityInterface` can be used anywhere an entity is expected:

```php
// Type hints work with the interface
function processEntity(EntityInterface $entity): array {
    return $entity->toArray();
}

// Works with both Entity subclasses and EntityInterface implementations
$result = processEntity(new MyModel());
$result = processEntity(User::from([...]));
```

> **Note:** The abstract `Entity` class provides a complete implementation with reflection-based schema generation, caching via `EntitySchemaCache`, `ArrayAccess`, and `JsonSerializable`. For most use cases, extending `Entity` is recommended. The `Entity` class itself uses `EntityTrait` internally.

### Non-Object Schemas

By default, schemas define an object because that is the most common use for a schema. If you want a schema to represent an array or even a basic type you define a single field with no name. The following example defines an array of objects (i.e. the output of a database query).

```php
$schema = Schema::parse([
    ':a' => [
        'id:i',
        'name:s',
        'birthday:dt'
    ]
]);
```

This schema would apply to something like the following data:

```php
[
    ['id' => 1, 'name' => 'George', 'birthday' => '1732-02-22'],
    ['id' => 16, 'name' => 'Abraham', 'birthday' => '1809-02-12'],
    ['id' => 32, 'name' => 'Franklin', 'birthday' => '1882-01-30']
]
```

### Optional Properties and Nullable Properties

When defining an object schema you can use a "?" to say that the property is optional. This means that the property can be completely omitted during validation. This is not the same a providing a **null** value for the property which is considered invalid for optional properties.

If you want a property to allow null values you can specify the `nullable` attribute on the property. There are two ways to do this:

```php
[
    // You can specify nullable as a property attribute.
    'opt1:s?' => ['nullable' => true],

    // You can specify null as an optional type in the declaration.
    'opt2:s|n?' => 'Another nullable, optional property.'
]
```

### Default Values

You can specify a default value with the `default` attribute. If the value is omitted during validation then the default value will be used. Note that default values are not applied during sparse validation.

## Validating Data

Once you have a schema you validate data using the **validate()** or **isValid()** methods.

### The Schema::validate() method

You pass the data you want to validate to **Schema::validate()** and it it either returns a cleaned copy of your data or throws a **ValidationException**.

```php
$schema = Schema::parse(['id:i', 'name:s']);
try {
    // $u1 will be ['id' => 123, 'name' => 'John']
    $u1 = $schema->validate(['id' => '123', 'name' => 'John']);

    // This will thow an exception.
    $u2 = $schema->validate(['id' => 'foo']);
} catch (ValidationException $ex) {
    // $ex->getMessage() will be: 'id is not a valid integer. name is required.'
}
```

Calling **validate()** on user-submitted data allows you to check your data early and bail out if it isn't correct. If you just want to check your data without throwing an exception the **isValid()** method is a convenience method that returns true or false depending on whether or not the data is valid.

```php
$schema = Schema::parse(['page:i', 'count:i?']);

if ($schema->isValid(['page' => 5]) {
    // This will be hit.
}

if ($schema->isValid(['page' => 2, 'count' => 'many']) {
    // This will not be hit because the data isn't valid.
}
```

### The ValidationException and Validation Classes

When you call **validate()** and validation fails a **ValidationException** is thrown. This exception contains a property that is a **Validation** object which contains more information about the fields that have failed.

If you are writing an API, you can **json_encode()** the **ValidationException** and it should provide a rich set of data that will help any consumer figure out exactly what they did wrong. You can also use various properties of the **Validation** property to help render the error output appropriately.

#### The Validation JSON Format

The `Validation` object and `ValidationException` both encode to a [specific format]('./open-api.json'). Here is an example:

```js
ValidationError = {
    "message": "string", // Main error message.
    "code": "integer", // HTTP-style status code.
    "errors": { // Specific field errors.
        "<fieldRef>": [ // Each key is a JSON reference field name.
            {
                "message": "string", // Field error message.
                "error": "string", // Specific error code, usually a schema attribute.
                "code": "integer" // Optional field error code.
            }
        ]
    }
}
```

This format is optimized for helping present errors to user interfaces. You can loop through the specific `errors` collection and line up errors with their inputs on a user interface. For deeply nested objects, the field name is a JSON reference.

## Schema References

OpenAPI allows for schemas to be accessed with references using the `$ref` attribute. Using references allows you to define commonly used schemas in one place and then reference them from many locations.

To use references you must:

1. Define the schema you want to reference somewhere.
2. Reference the schema with a `$ref` attribute.
3. Add a schema lookup function to your main schema with `Schema::setRefLookp()`

### Defining a Reusable Schema

The OpenAPI specification places all reusable schemas under `/components/schemas`. If you are defining everything in a big array that is a good place to put them.

```php
$components = [
    'components' => [
        'schemas' => [
            'User' => [
                'type' => 'object',
                'properties' => [
                    'id' => [
                        'type' => 'integer'
                    ],
                    'username' => [
                        'type' => 'string'
                    ]
                ]
            ]
        ]
    ]
]
```

### Referencing Schemas With `$ref`

Reference the schema's path with keys separated by `/` characters.

```php
$userArray = [
    'type' => 'array',
    'items' => [
        '$ref' => '#/components/schemas/User'
    ]
]
```

### Using `Schema::setRefLookup()` to Resolve References

The `Schema` class has a `setRefLookup()` method that lets you add a callable that is use to resolve references. The callable should have the following signature:

```php
function(string $ref): array|Schema|null {
   ...
}
```

The function takes the string from the `$ref` attribute and returns a schema array, `Schema` object, or **null** if the schema cannot be found. Garden Schema has a default implementation of a ref lookup in the `ArrayRefLookup` class that can resolve references from a static array. This should be good enough for most uses, but you are always free to define your own.

You can put everything together like this:

```php
$sch = new Schema($userArray);
$sch->setRefLookup(new ArrayRefLookup($components));

$valid = $sch->validate(...);
```

The references are resolved during validation so if there are any mistakes in your references then a `RefNotFoundException` is thrown during validation, not when you set your schema or ref lookup function.

## Schema Polymorphism

Schemas have some support for implementing schema polymorphism by letting you validate an object against different schemas depending on its value.

### The `discriminator` Property

The `discriminator` of a schema lets you specify an object property that specifies what type of object it is. That property is then used to reference a specific schema for the object. The discriminator has the following format:

```json5
{
    "discriminator": {
        "propertyName": "<string>", // Name of the property used to reference a schema.
        "mapping": {
          "<propertyValue1>": "<ref>", // Reference to a schema.
          "<propertyValue>": "<alias>" // Map a value to another value.
        }
    }
}
```

You can see above that the `propertyName` specifies which property is used as the discriminator. There is also an optional `mapping` property that lets you control how schemas are mapped to values. discriminators are resolved int he following way:

1. The property value is mapped using the mapping property.
2. If the value is a valid JSON reference then it is looked up. Only values in mappings can specify a JSON reference in this way.
3. If the value is not a valid JSON reference then it is is prepended with `#/components/schemas/` to make a JSON reference.

Here is an example at work:

```json5
{
  "discriminator": {
    "propertyName": "petType",
    "mapping": {
      "dog": "#/components/schemas/Dog", // A direct reference.
      "fido": "Dog" // An alias that will be turned into a reference.
    }
  }
}
```

### The `oneOf` Property

The `oneOf` property works in conjunction with the `discriminator` to limit the schemas that the object is allowed to validate against. If you don't specify `oneOf` then any schemas under `#/components/schemas` are fair game.

To use the `oneOf` property you must specify `$ref` nodes like so:

```json5
{
  "oneOf": [
    { "$ref": "#/components/schemas/Dog" },
    { "$ref": "#/components/schemas/Cat" },
    { "$ref": "#/components/schemas/Mouse" },
  ],
  "discriminator": {
    "propertyType": "species"
  }
}
```

In the above example the "species" property will be used to construct a reference to a schema. That reference must match one of the references in the `oneOf` property.

*If you are familiar with with OpenAPI spec please note that inline schemas are not currently supported for oneOf in Garden Schema.*


## Validation Options

Both **validate()** and **isValid()** can take an additional **$options** argument which modifies the behavior of the validation slightly, depending on the option.

### The `request` Option

You can pass an option of `['request' => true]` to specify that you are validating request data. When validating request data, properties that have been marked as `readOnly: true` will be treated as if they don't exist, even if they are marked as required.

### The `response` Option

You can pass an option of `['response' => true]` to specify that you are validating response data. When validating response data, properties that have been marked as `writeOnly: true` will be treated as if they don't exist, even if they are marked as required.

### The `sparse` Option

You can pass an option of `['sparse' => true]` to specify a sparse validation. When you do a sparse validation, missing properties do not give errors and the sparse data is returned. Sparse validation allows you to use the same schema for inserting vs. updating records. This is common in databases or APIs with POST vs. PATCH requests.

## Flags

Flags can be applied a schema to change it's inherit validation.

```php
use Garden\Schema\Schema;
$schema = Schema::parse([]);

// Enable a flag.
$schema->setFlag(Schema::VALIDATE_STRING_LENGTH_AS_UNICODE, true);

// Disable a flag.
$schema->setFlag(Schema::VALIDATE_STRING_LENGTH_AS_UNICODE, false);

// Set all flags together.
$schema->setFlags(Schema::VALIDATE_STRING_LENGTH_AS_UNICODE & Schema::VALIDATE_EXTRA_PROPERTY_NOTICE);

// Check if a flag is set.
$schema->hasFlag(Schema::VALIDATE_STRING_LENGTH_AS_UNICODE); // true
```

### `VALIDATE_STRING_LENGTH_AS_UNICODE`

By default, schema's validate str lengths in terms of bytes. This is useful because this is the common
unit of storage for things like databases.

Some unicode characters take more than 1 byte. An emoji like 😱 takes 4 bytes for example.

Enable this flag to validate unicode character length instead of byte length.

### `VALIDATE_EXTRA_PROPERTY_NOTICE`

Set this flag to trigger notices whenever a validated object has properties not defined in the schema.

### `VALIDATE_EXTRA_PROPERTY_EXCEPTION`

Set this flag to throw an exception whenever a validated object has properties not defined in the schema.

## Custom Validation with addValidator()

You can customize validation with `Schema::addValidator()`. This method lets you attach a callback to a schema path. The callback has the following form:

```php
function (mixed $value, ValidationField $field): bool {
}
```

The callback should `true` if the value is valid or `false` otherwise. You can use the provided `ValidationField` to add custom error messages.

## Filtering Data

You can filter data before it is validating using `Schema::addFilter()`. This method lets you filter data at a schema path. The callback has the following form:

```php
function (mixed $value, ValidationField $field): mixed {
}
```

The callback should return the filtered value. Filters are called before validation occurs so you can use them to clean up date you know may need some extra processing.

The `Schema::addFilter()` also accepts  `$validate` parameter that allows your filter to validate the data and bypass default validation. If you are validating date in this way you can add custom errors to the `ValidationField` parameter and return `Invalid::value()` your validation fails.

### Format Filters

You can also filter all fields with a particular format using the `Schema::addFormatFilter()`. This method works similar to `Schema::addFilter()` but it applies to all fields that match the given `format`. You can even use format filters to override default format processing.

```php
$schema = new Schema([...]);

// By default schema returns instances of DateTimeImmutable, instead return a string.
$schema->addFormatFilter('date-time', function ($v) {
    $dt = new \DateTime($v);
    return $dt->format(\DateTime::RFC3339);
}, true);
```

## Overriding the Validation Class and Localization

Since schemas generate error messages, localization may be an issue. Although the Garden Schema doesn't offer any localization capabilities itself, it is designed to be extended in order to add localization yourself. You do this by subclassing the **Validation** class and overriding its **translate()** method. Here is a basic example:

```php
class LocalizedValidation extends Validation {
    public function translate($str) {
        if (substr($str, 0, 1) === '@') {
            // This is a literal string that bypasses translation.
            return substr($str, 1);
        } else {
            return gettext($str);
        }
    }
}

// Install your class like so:
$schema = Schema::parse([...]);
$schema->setValidationClass(LocalizedValidation::class);
```

There are a few things to note in the above example:

- When overriding **translate()** be sure to handle the case where a string starts with the '@' character. Such strings should not be translated and have the character removed.

- You tell a **Schema** object to use your specific **Validation** subclass with the **setValidationClass()**. This method takes either a class name or an object instance. If you pass an object it will be cloned every time a validation object is needed. This is good when you want to use dependency injection and your class needs more sophisticated instantiation.

## JSON Schema Support

The **Schema** object is a wrapper for an [OpenAPI Schema](https://github.com/OAI/OpenAPI-Specification/blob/master/versions/3.0.0.md#schemaObject) array. This means that you can pass a valid JSON schema to Schema's constructor. The table below lists the JSON Schema properties that are supported.

| Property                                                                                            | Applies To | Notes                                                                                                                                     |
|-----------------------------------------------------------------------------------------------------| ---------- |-------------------------------------------------------------------------------------------------------------------------------------------|
| [allOf](http://json-schema.org/latest/json-schema-validation.html#rfc.section.6.7.1)                | Schema[] | An instance validates successfully against this keyword if it validates successfully against all schemas defined by this keyword's value. |
| [multipleOf](http://json-schema.org/latest/json-schema-validation.html#rfc.section.6.2.1)           | integer/number | A numeric instance is only valid if division by this keyword's value results in an integer.                                               |
| [maximum](http://json-schema.org/latest/json-schema-validation.html#rfc.section.6.2.2)              | integer/number | If the instance is a number, then this keyword validates only if the instance is less than or exactly equal to "maximum".                 |
| [exclusiveMaximum](http://json-schema.org/latest/json-schema-validation.html#rfc.section.6.2.3)     | integer/number | If the instance is a number, then the instance is valid only if it has a value strictly less than (not equal to) "exclusiveMaximum".      |
| [minimum](http://json-schema.org/latest/json-schema-validation.html#rfc.section.6.2.4)              | integer/number | If the instance is a number, then this keyword validates only if the instance is greater than or exactly equal to "minimum".              |
| [exclusiveMinimum](http://json-schema.org/latest/json-schema-validation.html#rfc.section.6.2.5)     | integer/number | If the instance is a number, then the instance is valid only if it has a value strictly greater than (not equal to) "exclusiveMinimum".   |
| [maxLength](http://json-schema.org/latest/json-schema-validation.html#rfc.section.6.6)              | string | Limit the unicode character length of a string.                                                                                           |
| [minLength](http://json-schema.org/latest/json-schema-validation.html#rfc.section.6.7)              | string | Minimum length of a string.                                                                                                               |
| maxByteLength                                                                                       | string | Maximum byte length of the the property.                                                                                                  |
| [pattern](http://json-schema.org/latest/json-schema-validation.html#rfc.section.6.8)                | string | A regular expression without delimiters. You can add a custom error message with the `x-patternMessageCode` field.                        |
| [items](http://json-schema.org/latest/json-schema-validation.html#rfc.section.6.9)                  | array | Ony supports a single schema.                                                                                                             |
| [maxItems](http://json-schema.org/latest/json-schema-validation.html#rfc.section.6.11)              | array | Limit the number of items in an array.                                                                                                    |
| [minItems](http://json-schema.org/latest/json-schema-validation.html#rfc.section.6.12)              | array | Minimum number of items in an array.                                                                                                      |
| [uniqueItems](http://json-schema.org/latest/json-schema-validation.html#rfc.section.6.4.5)          | array | All items must be unique.                                                                                                                 |
| [maxProperties](http://json-schema.org/latest/json-schema-validation.html#rfc.section.6.5.1)        | object | Limit the number of properties on an object.                                                                                              |
| [minProperties](http://json-schema.org/latest/json-schema-validation.html#rfc.section.6.5.2)        | object | Minimum number of properties on an object.                                                                                                |
| [additionalProperties](http://json-schema.org/latest/json-schema-validation.html#rfc.section.6.5.6) | object | Validate additional properties against a schema. Can also be **true** to always validate.                                                 |
| [required](http://json-schema.org/latest/json-schema-validation.html#rfc.section.6.17)              | object | Names of required object properties.                                                                                                      |
| [properties](http://json-schema.org/latest/json-schema-validation.html#rfc.section.6.18)            | object | Specify schemas for object properties.                                                                                                    |
| [enum](http://json-schema.org/latest/json-schema-validation.html#rfc.section.6.23)                  | any | Specify an array of valid values.                                                                                                         |
| [type](http://json-schema.org/latest/json-schema-validation.html#rfc.section.6.25)                  | any | Specify a type of an array of types to validate a value.                                                                                  |
| [default](http://json-schema.org/latest/json-schema-validation.html#rfc.section.7.3)                | object | Applies to a schema that is in an object property.                                                                                        |
| [format](http://json-schema.org/latest/json-schema-validation.html#rfc.section.8.3)                 | string | Support for date-time, email, ipv4, ipv6, ip, uri, uuid.                                                                                  |
| [oneOf](http://json-schema.org/latest/json-schema-validation.html#rfc.section.6.7.3)                | object | Works with the `discriminator` property to validate against a dynamic schema.                                                             |

## OpenAPI Schema Support

OpenAPI defines some extended properties that are applied during validation.

| Property | Type | Notes |
| -------- | ---- | ----- |
| nullable | boolean | If a field is nullable then it can also take the value **null**. |
| readOnly | boolean | Relevant only for Schema "properties" definitions. Declares the property as "read only". This means that it MAY be sent as part of a response but SHOULD NOT be sent as part of the request. If the property is marked as readOnly being true and is in the required list, the required will take effect on the response only. |
| writeOnly | boolean |  Relevant only for Schema "properties" definitions. Declares the property as "write only". Therefore, it MAY be sent as part of a request but SHOULD NOT be sent as part of the response. If the property is marked as writeOnly being true and is in the required list, the required will take effect on the request only. |
| [discriminator](https://github.com/OAI/OpenAPI-Specification/blob/master/versions/3.0.0.md#discriminatorObject) | object | Validate against a dynamic schema based on a property value. |
