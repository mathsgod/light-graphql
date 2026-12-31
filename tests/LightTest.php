<?php

declare(strict_types=1);

namespace Tests;

use GraphQL\Attribute\{Field,Fields,Query,Type,Mutation};
use GraphQL\Server;
use Examples\{CustomerFilter,CustomerOrder};
use Light\GraphQL\Attribute\{LoadModel,Paginate,Relation,Security};
use Light\GraphQL\Engine;
use PHPUnit\Framework\TestCase;

final class LightTest extends TestCase
{
    public function testSqliteQuery(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Requires Light DB and pdo_sqlite');
        }
        require_once dirname(__DIR__) . '/examples/CustomerFilter.php';
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec("CREATE TABLE Customer(id INTEGER PRIMARY KEY, name TEXT NOT NULL, age INTEGER, password TEXT)");
        $pdo->exec("INSERT INTO Customer VALUES(1,'Ada',NULL,'hidden'),(2,'Bob',22,'secret')");
        $pdo->exec("CREATE TABLE Purchase(id INTEGER PRIMARY KEY, customer_id INTEGER NOT NULL)");
        $pdo->exec("INSERT INTO Purchase VALUES(3,2),(4,2)");
        $db = new \Light\Db\Database($pdo);
        $controller = new class ($db) {
            public int $pageCalls = 0;

            public function __construct(private \Light\Db\Database $db) {}

            #[Query,Paginate(Customer::class)]
            public function page(?CustomerFilter $filter = null, CustomerOrder $orderBy = CustomerOrder::ID, bool $descending = false): \Light\Db\Query
            {
                ++$this->pageCalls;
                $query = Customer::on($this->db)->query();
                return ($filter?->apply($query) ?? $query)->orderBy($orderBy->value, $descending);
            }

            #[Query]
            public function customers(): \Light\Db\Query
            {
                return Customer::on($this->db)->query(['id' => 2]);
            }
        };
        $server = Engine::database($db, [$controller::class => ['customers' => Customer::class]], maxComplexity: 50)->register($controller);
        $expensive = $server->execute('{page(limit:20){items{id purchases{id}} total}}');
        self::assertSame(63, $expensive->complexity);
        self::assertTrue($expensive->hasErrors());
        self::assertSame(0, $controller->pageCalls);
        self::assertSame(['data' => ['page' => ['items' => [['id' => '2', 'purchases' => [['id' => '3'], ['id' => '4']]]], 'total' => 2]]], $server->execute('{page(limit:1,page:2){items{id purchases{id}} total}}')->toArray());
        self::assertSame(['page' => ['items' => [['name' => 'Bob']], 'total' => 1]], $server->execute('{page(filter:{age:22}){items{name} total}}')->data);
        self::assertSame(['page' => ['items' => [['name' => 'Bob'], ['name' => 'Ada']]]], $server->execute('{page(orderBy:NAME,descending:true){items{name}}}')->data);
        self::assertTrue($server->execute('{page(orderBy:PASSWORD){total}}')->hasErrors());
        self::assertTrue($server->execute('{page(filter:{password:"secret"}){total}}')->hasErrors());
        self::assertStringContainsString("id: ID!\n  name: String!\n  age: Int\n", $server->schema()->toSDL());
        self::assertSame(['data' => ['customers' => [['id' => '2', 'name' => 'Bob', 'age' => 22]]]], $server->execute('{customers{id name age}}')->toArray());
        self::assertTrue($server->execute('{customers{password}}')->hasErrors());
    }

    public function testLoadModelUsesConfiguredDatabaseAndSecurityChecksTheLoadedRow(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Requires pdo_sqlite');
        }
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec("CREATE TABLE Customer(id INTEGER PRIMARY KEY, name TEXT NOT NULL, age INTEGER)");
        $pdo->exec("INSERT INTO Customer VALUES(1,'Ada',17),(2,'Bob',22)");
        $server = Engine::database(new \Light\Db\Database($pdo))->register(new class {
            #[Query]
            public function name(#[LoadModel] Customer $customer): string
            {
                return $customer->name;
            }

            #[Mutation, Security('customer.age >= 18', failWith: false)]
            public function rename(#[LoadModel('customerId')] Customer $customer, string $name): bool
            {
                $customer->name = $name;
                $customer->save();
                return true;
            }
        });
        $query = 'mutation {minor:rename(customerId:1,name:"X") adult:rename(customerId:2,name:"Y")}';
        self::assertSame(['data' => ['minor' => false, 'adult' => true]], $server->execute($query)->toArray());
        self::assertSame(['minor' => 'Ada', 'adult' => 'Y'], $server->execute('{minor:name(id:1) adult:name(id:2)}')->data);
        self::assertSame('Record not found.', $server->execute('{name(id:3)}')->errors[0]['message']);
    }

    public function testLightDb(): void
    {
        $controller = new class {
            #[Query]
            public function user(): LightUser
            {
                $user = new LightUser();
                $user->user_id = 1;
                $user->name = 'Ray';
                $user->password = 'secret';
                return $user;
            }
        };
        $server = (new Server(propertyType: fn($class, $property) => $property === 'name' ? 'String!' : null))->register($controller);
        self::assertSame(['data' => ['user' => ['id' => '1', 'name' => 'Ray']]], $server->execute('{user{id name}}')->toArray());
        self::assertTrue($server->execute('{user{password}}')->hasErrors());
    }
}

#[Type]
#[Fields('id')]
class Purchase extends \Light\Db\Model {}
#[Type]
#[Fields('id', 'name', 'age')]
#[Relation('purchases', Purchase::class, 'id', 'customer_id', many: true)]
class Customer extends \Light\Db\Model {}
#[Type]
#[Field('user_id', 'ID!', name: 'id')]
#[Fields('name')]
class LightUser extends \Light\Db\Model {}
