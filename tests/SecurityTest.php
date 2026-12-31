<?php

declare(strict_types=1);

namespace Tests;

use GraphQL\Attribute\{Field, Mutation, Query, Type};
use GraphQL\Exception\UserError;
use Laminas\Diactoros\ServerRequest;
use Light\Db\Model;
use Light\GraphQL\Attribute\{Autowire, FailWith, InjectUser, LoadModel, Logged, Paginate, Right, Security};
use Light\GraphQL\Security\{AuthenticationInterface, AuthorizationInterface, Denial};
use Light\GraphQL\Server;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

#[Type]
final readonly class Viewer
{
    public function __construct(#[Field] public int $id, private bool $admin = false) {}

    public function is(string $role): bool
    {
        return $role === 'Administrators' && $this->admin;
    }

    #[Field, Right('delete'), FailWith(value: false)]
    public function canDelete(#[InjectUser] ?Viewer $by): bool
    {
        return $by === $this;
    }

    #[Field, FailWith(['value' => null]), Right('storage'), Logged]
    public function storage(): string
    {
        return 'private';
    }

    #[Field, Security('this.is("Administrators")', failWith: null)]
    public function secret(): string
    {
        return 'admin only';
    }
}

final class Identity implements AuthenticationInterface, AuthorizationInterface
{
    public array $checks = [];

    public function __construct(private ?Viewer $user, private array $permissions = []) {}

    public function getUser(): ?Viewer { return $this->user; }

    public function isLogged(): bool { return $this->user !== null; }

    public function isAllowed(string $right, mixed $subject = null): bool
    {
        $this->checks[] = [$right, $subject];
        return in_array($right, $this->permissions, true);
    }
}

#[Type, Field('address', name: 'email')]
final readonly class Profile
{
    public function __construct(
        public int $id,
        #[Logged, Right('email'), Security('this.id == user.id'), FailWith(null)]
        public string $address,
    ) {}
}

final class ProtectedModel extends Model
{
    public static array $events = [];
    private int $owner;

    public static function Get(int|string|array|null $key): ?static
    {
        self::$events[] = ['load', $key];
        if ($key === 404) {
            return null;
        }
        $record = new self();
        $record->owner = $key;
        return $record;
    }

    public function canDelete(Viewer $viewer): bool
    {
        self::$events[] = ['authorize', $viewer->id];
        return $this->owner === $viewer->id;
    }

    public function is(string $role): bool
    {
        return $role === 'Administrators' && $this->owner === 1;
    }
}

final class ProtectedController
{
    #[Query]
    public function viewer(#[InjectUser] ?Viewer $user): ?Viewer
    {
        return $user;
    }

    #[Query]
    public function identity(#[InjectUser] Viewer $user): int
    {
        return $user->id;
    }

    #[Query]
    public function ownRecord(#[LoadModel] ProtectedModel $obj, #[InjectUser] Viewer $viewer): bool
    {
        return $obj->canDelete($viewer);
    }

    #[Mutation, Right('delete'), Logged, Security('obj.canDelete(user)', failWith: false)]
    public function deleteUser(#[LoadModel] ProtectedModel $obj): bool
    {
        ProtectedModel::$events[] = ['delete'];
        return true;
    }

    #[Mutation, Logged, Right('password'), FailWith(false)]
    #[Security('user.is("Administrators") or not obj.is("Administrators")')]
    public function changePassword(#[LoadModel(id: 'userId')] ProtectedModel $obj): bool
    {
        return true;
    }

    #[Mutation, Logged]
    #[Security("is_granted('user.role.add') and is_granted('user.role.remove')")]
    public function updateRoles(#[Autowire] AuthorizationInterface $roles, #[InjectUser] Viewer $user): bool
    {
        return $roles instanceof Identity && $user->id === 1;
    }

    #[Query, Right('first'), Right('second'), FailWith(false)]
    public function allRights(): bool { return true; }

    #[Query, Security("is_logged() and is_granted('check', user)", failWith: false)]
    #[Security('user.id == id', failWith: false)]
    public function member(int $id): bool { return true; }

    #[Query, Logged, Security('user.id == 1', failWith: null), FailWith(false)]
    public function restricted(): bool { return true; }

    #[Query, Logged, Right('delete'), FailWith(false)]
    public function throws(): bool
    {
        throw new UserError('Business error');
    }
}

final class SecurityTest extends TestCase
{
    private Server $server;

    protected function setUp(): void
    {
        ProtectedModel::$events = [];
        $this->server = (new Server())->registerController(ProtectedController::class);
    }

    public function testDenialBeforeLoadingAndObjectCheckBeforeMutation(): void
    {
        $query = 'mutation {deleteUser(id:7)}';
        $guest = new Identity(null, ['delete']);
        $this->server->setAuthentication($guest);
        self::assertSame(Denial::LOGIN_REQUIRED, $this->server->executeQuery($query)->errors[0]['message']);
        self::assertSame([], $guest->checks);
        $this->server->setAuthentication(new Identity(new Viewer(7)));
        self::assertSame(Denial::FORBIDDEN, $this->server->executeQuery($query)->errors[0]['message']);
        self::assertSame([], ProtectedModel::$events);

        $this->server->setAuthentication(new Identity(new Viewer(8), ['delete']));
        self::assertSame(['data' => ['deleteUser' => false]], $this->server->executeQuery($query)->toArray());
        self::assertSame([['load', 7], ['authorize', 8]], ProtectedModel::$events);

        ProtectedModel::$events = [];
        $this->server->setAuthentication(new Identity(new Viewer(7), ['delete']));
        self::assertSame(['data' => ['deleteUser' => true]], $this->server->executeQuery($query)->toArray());
        self::assertSame([['load', 7], ['authorize', 7], ['delete']], ProtectedModel::$events);
        self::assertSame('Business error', $this->server->executeQuery('{throws}')->errors[0]['message']);
    }

    public function testRequiredUserPrecedesEarlierModelParameter(): void
    {
        $result = $this->server->executeQuery('{ownRecord(id:404)}');
        self::assertSame(Denial::LOGIN_REQUIRED, $result->errors[0]['message']);
        self::assertSame([], ProtectedModel::$events);
        $this->server->setAuthentication(new Identity(new Viewer(1)));
        self::assertSame(['ownRecord' => true], $this->server->executeQuery('{ownRecord(id:1)}')->data);
    }

    public function testModelArgumentValidationAndMissingRecord(): void
    {
        $this->server->setAuthentication(new Identity(new Viewer(7), ['delete']));
        $sdl = $this->server->getEngine()->schema()->toSDL();
        self::assertStringContainsString('deleteUser(id: Int!): Boolean!', $sdl);
        self::assertStringContainsString('changePassword(userId: Int!): Boolean!', $sdl);
        self::assertStringContainsString('identity: Int!', $sdl);
        self::assertStringContainsString('updateRoles: Boolean!', $sdl);
        self::assertStringNotContainsString('ProtectedModel', $sdl);
        foreach (['deleteUser', 'deleteUser(id:"7")', 'deleteUser(id:7,obj:7)', 'deleteUser(id:null)'] as $field) {
            self::assertTrue($this->server->executeQuery('mutation {' . $field . '}')->hasErrors());
        }
        self::assertSame([], ProtectedModel::$events);
        $result = $this->server->executeQuery('mutation Delete($id:Int!){remove:deleteUser(id:$id)}', ['id' => 404]);
        self::assertSame([['message' => 'Record not found.', 'path' => ['remove']]], $result->errors);
        self::assertSame([['load', 404]], ProtectedModel::$events);
    }

    public function testRoleExpressionsAndSeparateAuthorizationProvider(): void
    {
        $this->server->setAuthentication(new Identity(new Viewer(1), ['user.role.add', 'user.role.remove']));
        $this->server->setAuthorization($roles = new Identity(null, ['user.role.add']));
        self::assertSame('Access denied.', $this->server->executeQuery('mutation {updateRoles}')->errors[0]['message']);
        self::assertSame([['user.role.add', null], ['user.role.remove', null]], $roles->checks);
        $this->server->setAuthorization(null);
        self::assertSame(['updateRoles' => true], $this->server->executeQuery('mutation {updateRoles}')->data);
        $this->server->setAuthentication(new Identity(new Viewer(2), ['password']));
        $query = 'mutation {first:changePassword(userId:1) second:changePassword(userId:2)}';
        self::assertSame(['first' => false, 'second' => true], $this->server->executeQuery($query)->data);
        $this->server->setAuthentication(new Identity(new Viewer(2, true), ['password']));
        self::assertSame(['first' => true, 'second' => true], $this->server->executeQuery($query)->data);
    }

    public function testSeparateAuthorizationFactoryCannotFallBackToAuthenticationOnFailure(): void
    {
        $this->server->setAuthentication($identity = new Identity(new Viewer(7), ['delete']));
        $this->server->setAuthorization(static fn(ServerRequestInterface $request) =>
            $request->getHeaderLine('X-Test-Policy') === 'deny' ? new Identity(null) : null);
        $request = (new ServerRequest())->withParsedBody(['query' => 'mutation {deleteUser(id:7)}']);
        $failed = $this->server->handle($request);
        self::assertSame('An internal server error occurred.', json_decode((string) $failed->getBody(), true)['errors'][0]['message']);
        $denied = $this->server->handle($request->withHeader('X-Test-Policy', 'deny'));
        self::assertSame(Denial::FORBIDDEN, json_decode((string) $denied->getBody(), true)['errors'][0]['message']);
        self::assertSame([], $identity->checks);
        self::assertSame([], ProtectedModel::$events);
    }

    public function testRepeatableChecksAndFallbackPrecedence(): void
    {
        $query = '{allRights member(id:1) restricted}';
        self::assertSame(['allRights' => false, 'member' => false, 'restricted' => false], $this->server->executeQuery($query)->data);
        $identity = new Identity($user = new Viewer(2), ['first', 'check']);
        $this->server->setAuthentication($identity);
        self::assertSame(['allRights' => false, 'member' => false, 'restricted' => null], $this->server->executeQuery($query)->data);
        self::assertContains(['check', $user], $identity->checks);
        $this->server->setAuthentication(new Identity(new Viewer(1), ['first', 'second', 'check']));
        self::assertSame(['allRights' => true, 'member' => true, 'restricted' => true], $this->server->executeQuery($query)->data);
    }

    public function testPerRequestIdentityAndNestedFields(): void
    {
        $calls = 0;
        $this->server->setAuthentication(static function (ServerRequestInterface $request) use (&$calls): Identity {
            ++$calls;
            return match ($request->getHeaderLine('X-Test-User')) {
                'owner' => new Identity(new Viewer(1, true), ['storage', 'delete']),
                'limited' => new Identity(new Viewer(2)),
                default => new Identity(null),
            };
        });
        $request = (new ServerRequest())->withParsedBody(['query' => '{viewer{id canDelete storage secret}}']);
        $cases = [
            'owner' => ['id' => 1, 'canDelete' => true, 'storage' => 'private', 'secret' => 'admin only'],
            'guest' => null,
            'limited' => ['id' => 2, 'canDelete' => false, 'storage' => null, 'secret' => null],
        ];
        foreach ($cases as $user => $expected) {
            $response = $this->server->handle($request->withHeader('X-Test-User', $user));
            self::assertSame(['data' => ['viewer' => $expected]], json_decode((string) $response->getBody(), true));
        }
        self::assertSame(3, $calls);
        $this->server->setAuthentication(null);
        self::assertSame(Denial::LOGIN_REQUIRED, $this->server->executeQuery('{identity}')->errors[0]['message']);
    }

    public function testGuardsOnPaginatedFields(): void
    {
        $controller = new class {
            public int $calls = 0;

            #[Query, Paginate(Viewer::class), Logged, Security('viewer.id == id', failWith: null)]
            public function viewers(#[InjectUser] Viewer $viewer, int $id): array
            {
                ++$this->calls;
                return [$viewer];
            }
        };
        $this->server->registerController($controller)->setAuthentication(new Identity(new Viewer(1)));
        $result = $this->server->executeQuery('{denied:viewers(id:2){total} ok:viewers(id:1,limit:1){items{id} perPage}}');
        self::assertSame(['data' => ['denied' => null, 'ok' => ['items' => [['id' => 1]], 'perPage' => 1]]], $result->toArray());
        self::assertSame(1, $controller->calls);
    }

    public function testClassLevelFieldHonorsGuardsOnTheAliasedProperty(): void
    {
        $this->server->registerController(new class {
            #[Query]
            public function profile(): Profile { return new Profile(1, 'owner@example.com'); }
        });
        $query = '{profile {contact:email}}';
        foreach ([new Identity(null), new Identity(new Viewer(1)), new Identity(new Viewer(2), ['email'])] as $identity) {
            $this->server->setAuthentication($identity);
            self::assertSame(['data' => ['profile' => ['contact' => null]]], $this->server->executeQuery($query)->toArray());
        }
        $this->server->setAuthentication(new Identity(new Viewer(1), ['email']));
        self::assertSame(['profile' => ['contact' => 'owner@example.com']], $this->server->executeQuery($query)->data);
    }

    public function testInvalidExpressionRejectedAtSchemaBuild(): void
    {
        $this->server->registerController(new class {
            #[Query, Security('unknown.canDelete(user)')]
            public function invalid(): bool { return true; }
        });
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Invalid Security expression');
        $this->server->getEngine()->schema();
    }

    public function testMissingSecurityImportCannotBeSilentlyIgnored(): void
    {
        $server = (new Server(engine: new \GraphQL\Server()))->registerController(new class {
            #[Query, \Missing\Right('read')]
            public function account(): string { return 'private'; }
        });
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Unresolved attribute Missing\Right');
        $server->getEngine()->schema();
    }

    public function testMissingInjectionImportCannotExposeUserAsAnArgument(): void
    {
        $this->server->registerController(new class {
            #[Query]
            public function invalid(#[\Missing\InjectUser] string $user): string
            {
                return $user;
            }
        });
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Unresolved attribute Missing\InjectUser');
        $this->server->getEngine()->schema();
    }

    public function testOnlyBooleansCanAuthorizeAndPublicArgumentsCannotImpersonateUser(): void
    {
        $controller = new class {
            public int $calls = 0;

            #[Query, Security('user.id == 1', failWith: false)]
            public function protectedAction(int $user): bool
            {
                ++$this->calls;
                return true;
            }

            #[Query, Security('"false"')]
            public function notBoolean(): ?bool
            {
                ++$this->calls;
                return true;
            }
        };
        $this->server->registerController($controller)->setAuthentication(new Identity(new Viewer(2)));
        self::assertSame(['protectedAction' => false], $this->server->executeQuery('{protectedAction(user:1)}')->data);
        $result = $this->server->executeQuery('{notBoolean}');
        self::assertSame('Internal server error', $result->errors[0]['message']);
        self::assertSame(0, $controller->calls);
    }

    public function testLoadModelRejectsInvalidDeclarations(): void
    {
        $server = (new Server())->registerController(new class {
            #[Query]
            public function invalid(#[LoadModel] ?ProtectedModel $obj = null): bool { return true; }
        });
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('LoadModel requires');
        $server->getEngine()->schema();
    }

    public function testCacheKeepsRulesAndUsesCurrentIdentity(): void
    {
        $this->server->setAuthentication(new Identity(new Viewer(7), ['delete']));
        $file = tempnam(sys_get_temp_dir(), 'gql');
        try {
            $this->server->getEngine()->compile($file);
            $other = (new Server())->registerController(ProtectedController::class);
            $other->getEngine()->load($file);
            $query = 'mutation {deleteUser(id:7)}';
            self::assertTrue($other->executeQuery($query)->hasErrors());
            self::assertSame([], ProtectedModel::$events);
            $other->setAuthentication(new Identity(new Viewer(8), ['delete']));
            self::assertSame(['deleteUser' => false], $other->executeQuery($query)->data);
            $other->setAuthentication(new Identity(new Viewer(7), ['delete']));
            self::assertSame(['deleteUser' => true], $other->executeQuery($query)->data);
        } finally {
            unlink($file);
        }
    }
}
