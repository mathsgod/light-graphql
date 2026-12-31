# mathsgod/light-graphql

`mathsgod/light-graphql` uses `mathsgod/graphql` for code-driven GraphQL. The
Light adapter adds controller discovery, service and user injection, access
checks, getter and input naming, JSON values, Light DB integration and HTTP handling.

## Local development

Check out the matching core in `../graphql` alongside this repository. Composer
links the local source through a path repository. Run `composer install` and
`composer test`. The SQLite integration test needs `pdo_sqlite`. Applications
using Light DB should require `mathsgod/light-db:^2.4` and configure the same
core path repository in their root composer.json during development. This branch
needs a core checkout with naming strategies, argument mapping, OneOf inputs and
invocation middleware. Recompile schema caches after updating the core.

## Server

```php
use GraphQL\Attribute\Query;
use Light\GraphQL\Server;

$server = new Server();
$server->registerController(new class {
    #[Query]
    public function hello(): string { return 'world'; }
});
$result = $server->executeQuery('{hello}')->toArray();
```

Pass a PSR-7 request to `$server->handle($request)` for a JSON response. HTTP
resolvers receive the request as context. The adapter supports a single JSON or
pre-parsed operation and multipart uploads with PSR-7 files, operations and map.
Use `UploadedFileInterface` for an Upload argument. The container and PSR-16
cache remain available through `getContainer()` and `getCache()`. Register the
engine before compiling or loading a schema cache.

For an existing core server, call `Engine::configure($engine, $relationLoader)`
once. The callback receives a Relation, unique keys and execution context and
returns rows with the configured foreign key. To use a custom engine with HTTP,
pass it to `new Server(engine: $engine)`.

## PSR-14 events

Pass a dispatcher to `Light\GraphQL\Server` or `Light\GraphQL\Engine::database()`.
The adapter forwards it to the GraphQL engine for both direct and HTTP execution.
With Light's League dispatcher you can register a listener like this.

```php
use GraphQL\Event\ExecutionCompleted;
use Light\GraphQL\Server;

$dispatcher = $app->eventDispatcher();
$dispatcher->subscribeTo(ExecutionCompleted::class, static function (ExecutionCompleted $event): void {
    error_log(sprintf('GraphQL completed in %.2f ms', $event->durationMs));
});
$server = new Server(eventDispatcher: $dispatcher);
```

Listen to `GraphQL\Event\ExecutionFailed` for results with errors, including partial
data. Requests rejected by HTTP middleware before reaching the engine emit no
GraphQL events. Avoid logging raw query text or response data.

## Getter names and JSON results

Light uses `GetterNamingStrategy` on exposed methods, including root operations.
`getUsers()` becomes `users`, `getName()` becomes `name` and `isActive()`
becomes `active`. A prefix needs an uppercase letter after it. Names such as
`issue()` and `getaway()` stay unchanged. Explicit names such as
`#[Field(name: 'displayName')]` take precedence. Properties keep their names.

```php
use GraphQL\Attribute\{Argument, Field, Query, Type};
use Light\GraphQL\Server;

#[Type]
final class Account
{
    #[Field]
    public function isActive(): bool { return true; }

    #[Field(outputType: '[mixed]')]
    public function getSessions(): array { return [['device' => 'web', 'age' => 0], null]; }
}

$server = (new Server())->registerController(new class {
    #[Query]
    public function getAccount(): Account { return new Account(); }

    #[Query(type: 'mixed!')]
    public function getPage(#[Argument('path')] string $route): array
    {
        return ['path' => $route, 'items' => [], 'next' => null];
    }
});
$result = $server->executeQuery('{ account { active sessions } page(path: "/home") }');
```

Light registers `mixed` as a JSON scalar. Select it without subfields.
`mixed` represents one nullable JSON value, `mixed!` requires a value and
`[mixed]` represents a nullable list of nullable JSON values. Native PHP
`mixed` maps to the nullable scalar. Use `type` or `outputType` for arrays,
untyped methods or explicit nullability. Return JSON primitives, arrays or
plain `stdClass` objects. Map models to the fields you want to expose first.
For a dynamic property, put `#[Field(name: 'result', outputType: 'mixed!')]`
on the type. Set `property` as well when its PHP name differs.
Nested values count toward the core server's `maxResultNodes` limit.

To override the getter convention, pass a `GraphQL\Schema\NamingStrategy` to
`new Server(namingStrategy: $strategy)` or `Engine::database($db, namingStrategy: $strategy)`.
For an existing engine, configure the strategy on the core server before handing
it to Light. A strategy that returns `$method->name` keeps the original PHP names.
See [the controller and HTTP tests](tests/CodeFirstTest.php).

## Controllers and services

```php
use Light\GraphQL\Server;

$server = new Server(container: $container);
$server->addControllerNamespace('App\\GraphQL\\Controller')
    ->registerController(App\Reports\ReportController::class);
```

Discovery scans a Composer namespace and its children for instantiable classes
with public `#[Query]`, `#[Mutation]` or `#[Subscription]` methods. Classes implementing
`Light\GraphQL\ExplicitController` or `Light\Framework\GraphQL\ExplicitController`
require a League Container definition or a manual `registerController()` call.
Repeated registrations through the adapter keep the first registration per class.
Register classes to resolve through PSR-11 on first use in each execution. The
container controls whether the instance is shared. Passing an object shares it
across executions.

Use `#[Autowire] Clock $clock` for a typed service or `#[Autowire('prefix')] string $prefix`
for a container ID. The request, Light context, container and active authentication
and authorization services can also be injected by type. A missing service uses
the PHP parameter default when available. Autowired parameters and `#[InjectUser]`
are hidden from the GraphQL schema.

## Authentication and access checks

Adopt `Light\GraphQL\Security\AuthenticationInterface` for `isLogged(): bool` and
`getUser(): ?object`, and `Light\GraphQL\Security\AuthorizationInterface` for
`isAllowed(string $right, mixed $subject = null): bool`. An authentication service
implementing both interfaces also supplies authorization. Use `setAuthorization()`
for a separate policy service. Both setters accept a service, a factory receiving
the current PSR-7 request (or `null` for a direct call), or `null` to clear the setting.
Factories must return the corresponding service even for guests. A guest's
authentication service returns `false` from `isLogged()` and `null` from `getUser()`.

```php
use Light\GraphQL\Security\AuthenticationInterface;
use Psr\Http\Message\ServerRequestInterface;

$server->setAuthentication(
    static fn(?ServerRequestInterface $request): AuthenticationInterface =>
        $authFactory->forRequest($request)
);
```

`handle()` and `executeQuery()` build a fresh context for each call. Use a factory
when the server handles multiple identities. HTTP resolvers using the core
`#[Context]` receive the PSR-7 request. Direct calls to the underlying core bypass
the adapter's factories, so pass `context: new Light\GraphQL\Context($auth, container: $container)`
to `execute()` or `subscribe()`.

### Protecting a mutation

Use `GraphQL\Attribute` for schema declarations and `Light\GraphQL\Attribute` for
Light services, model lookups and access checks. Permission scanners should
inspect `Light\GraphQL\Attribute\Right::class`.

```php
use GraphQL\Attribute\{Mutation, Query};
use Light\GraphQL\Attribute\{Autowire, FailWith, InjectUser, LoadModel, Logged, Right, Security};
use App\Model\User;
use App\Service\AccountService;

final class AccountController
{
    #[Query, Logged, FailWith(null)]
    public function myName(#[InjectUser] User $viewer): string
    {
        return $viewer->name;
    }

    #[Mutation, Logged, Right('user.delete')]
    #[Security('obj.canDelete(user)', failWith: false)]
    public function deleteUser(#[LoadModel] User $obj, #[Autowire] AccountService $accounts): bool
    {
        return $accounts->delete($obj);
    }
}
```

The public mutation is `deleteUser(id: Int!): Boolean!`. Execution proceeds in this order.

1. `#[Logged]` checks login and every `#[Right]` checks its permission before
   parameter resolution or controller creation.
2. `#[InjectUser]` supplies the current user. A nullable parameter accepts a
   guest. A required user is checked before model lookups, even when declared last.
   `#[LoadModel]` loads a required Light DB model by integer ID. Use
   `#[LoadModel('customerId')]` to rename the public argument. A missing row
   raises `Record not found.`
3. `#[Security]` evaluates a trusted Symfony ExpressionLanguage expression before
   the method runs. Use PHP parameter names, `this`, `user`, `authenticationService`,
   `authorizationService`, `is_logged()` or `is_granted("permission", obj)`.
   The reserved variables take precedence over client arguments. Every expression
   must return a boolean and pass for the method to run.
4. A denied access check raises a GraphQL error by default. `#[FailWith(false)]`
   or `#[FailWith(null)]` supplies a field fallback. The framework's
   `#[FailWith(['value' => null])]` form also works. A per-expression `failWith`
   overrides the field fallback. A null fallback makes the field nullable.
   Lookup and resolver errors still propagate.

## Input type mapping

Use the core attributes for both constructor and property inputs. Run
`php examples/InputMapping.php` for a [complete create and update example](examples/InputMapping.php).

```php
use GraphQL\Attribute\{Field, Input, ListOf, UseInputType};

#[Input(name: 'CreateUserInput', default: true)]
#[Input(name: 'UpdateUserInput', partial: true)]
#[Input(name: 'UpdateMyInput', partial: true)]
final class UserInput
{
    #[Field(for: ['CreateUserInput', 'UpdateUserInput'])]
    public string $username;

    #[Field(for: 'CreateUserInput'), ListOf('string')]
    public array $roles = [];

    #[Field]
    public ?string $phone;
}
```

| Controller parameter | GraphQL argument | Allowed fields |
| --- | --- | --- |
| `UserInput $data` | `data: CreateUserInput!` | `username` (required), `roles`, `phone` |
| `#[UseInputType('UpdateUserInput')] UserInput $data` | `data: UpdateUserInput!` | `username`, `phone` |
| `#[UseInputType(inputType: 'UpdateMyInput')] UserInput $data` | `data: UpdateMyInput!` | `phone` |

Mark a property-based variant with `partial: true` to allow partial updates.
Use writable public properties without hooks and a class without constructor
parameters. Omitted properties stay uninitialized, even when a create
variant uses a PHP default such as `roles = []`.
An explicit `phone: null` clears the phone, while `username: null` fails validation
because `username` is a PHP `string`.

After authorization, bind only the properties exposed for the update and
writable on your model. For an input whose fields match those model properties,
`get_object_vars()` preserves explicit `null`, `false`, zero and empty strings.

```php
$user->bind(get_object_vars($data));
$user->save();
```

For an unnamed `#[Input]` class without a constructor, Light appends `Input`
unless the class name already ends with it. Constructor inputs keep their PHP
short name. An explicit name takes precedence in both cases.

Prefer `#[ListOf(Setting::class)]` for typed lists. Light also reads PHPDoc lists
such as `@var string[]|null` and `@param Setting[] $fields` with phpDocumentor
during schema construction. Keep PHP comments enabled when compiling schemas
that depend on these tags. An explicit `ListOf` takes precedence.

For JSON input use `#[Field(inputType: 'mixed')] public mixed $customFields = null;`.
The `mixed` scalar accepts JSON values, including nested associative arrays.
Controller arguments can declare `mixed $data`, `#[Argument(type: 'mixed!')] mixed $data`
or use `@param mixed $data` on an untyped parameter. Use the core `#[Input, OneOf]`
for mutually exclusive fields. Light's input naming rules still apply. See the
[HTTP and SQLite tests](tests/InputMappingTest.php) for request variables,
schema caching and partial updates after access checks.

## Light DB

`Engine::database($db)` selects the database for `#[LoadModel]` and enables SQL
column inference for explicitly exposed fields and a default whereIn loader.
Without an explicit database, `#[LoadModel]` uses the model's default `Get()`.
Supply a scoped loader via `relationLoader:`
for tenant or permission filtering. Batch reads can precede nested middleware.
Use explicit field types for unsupported columns or conversions.

For an unpaginated method returning `Light\Db\Query`, use the core attribute
`#[ListOf(Customer::class)]` or map the method when creating the engine, e.g.
`Engine::database($db, [DirectoryController::class => ['customers' => Customer::class]])`.
The model determines the GraphQL list element type. The method's PHP return
type determines list nullability. Recompile cached schemas when mappings change.

## Paginated Light queries

The following example uses the two types in [CustomerFilter.php](examples/CustomerFilter.php).
Load the example file before registering the controller. The filter accepts equality conditions on name and age.
The order enum allows only ID and NAME. Apply application-specific access restrictions to the base query and related rows.

```php
use Examples\{CustomerFilter, CustomerOrder};
use GraphQL\Attribute\{Fields, Query, Type};
use Light\GraphQL\Attribute\{Paginate, Relation};
use Light\GraphQL\Engine;
use Light\Db\{Database, Model, Query as DbQuery};

#[Type, Fields('id')]
class Purchase extends Model {}

#[Type, Fields('id', 'name', 'age')]
#[Relation('purchases', Purchase::class, 'id', 'customer_id', many: true)]
class Customer extends Model {}

final class CustomerDirectory
{
    public function __construct(private Database $db) {}

    #[Query, Paginate(Customer::class, defaultLimit: 20, maxLimit: 100)]
    public function customers(
        ?CustomerFilter $filter = null,
        CustomerOrder $orderBy = CustomerOrder::ID,
        bool $descending = false,
    ): DbQuery {
        $query = Customer::on($this->db)->query();
        return ($filter?->apply($query) ?? $query)->orderBy($orderBy->value, $descending);
    }
}

$engine = Engine::database($db)->register(new CustomerDirectory($db));
```

```graphql
{
  customers(filter: {age: 22}, orderBy: NAME, page: 1, limit: 10) {
    items { id name purchases { id } }
    total page perPage lastPage hasMore
  }
}
```

Pagination accepts arrays or immutable countable queries with offset and limit.
The server fetches rows only for `items` and computes the count only for metadata that needs it.
Each selected relation batches keys across its parent list and caches matches within one operation.
For a to-one relation omit `many: true` and supply the local foreign key and remote unique key.

## Query complexity

`#[Paginate]` automatically multiplies the cost of the fields inside `items`
by the requested `limit` or the configured `defaultLimit`. The page field,
`items` itself and metadata such as `total` count once per selection.
The default `maxComplexity` is 10000. A request above the limit fails before
the controller method or any relation loader runs. The separate `maxLimit`
still bounds each page.

```php
use Light\GraphQL\Server;

$engine = Engine::database($db, maxComplexity: 100);
$server = (new Server(engine: $engine))->registerController(new CustomerDirectory($db));
$query = 'query Page($n:Int!){customers(limit:$n){items{id name} total}}';
$score = $server->calculateComplexity($query, ['n' => 10], 'Page'); // 23
$result = $server->executeQuery($query, ['n' => 50], 'Page');
echo $result->complexity; // 103, rejected
```

For controllers that use the default engine, use `new Server(maxComplexity: 100)`.
For the Light DB models above, `Engine::database()` configures column inference
and the limit together. Set the limit on the engine whenever you supply one.
Passing both `engine` and `maxComplexity` to the adapter raises an exception.

Use `#[\GraphQL\Attribute\Complexity(cost: 5)]` on a paginated query to change
its base cost. The automatic `limit` multiplier on `items` remains in force.
For ordinary lists, add `#[\GraphQL\Attribute\Complexity(multiplier: 'limit')]`
to a method accepting a positive `int $limit`. See the
[pagination and HTTP tests](tests/ComplexityTest.php) for aliases, fragments
and cached schemas.
