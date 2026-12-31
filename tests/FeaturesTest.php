<?php

declare(strict_types=1);

namespace Tests;

use GraphQL\Attribute\{Type,Field,Query};
use Light\GraphQL\Attribute\{Paginate,Relation};
use Light\GraphQL\Engine;
use GraphQL\Execution\ResolveInfo;
use GraphQL\Server;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

#[Type]
#[Relation('parent', Entry::class, 'parentId', 'id')]
#[Relation('children', Entry::class, 'id', 'parentId', many: true)]
final class Entry
{
    public function __construct(#[Field] public int $id, public ?int $parentId = null) {}

    #[Field]
    public function path(ResolveInfo $info): string
    {
        return implode('.', $info->path());
    }
}

final class Feed
{
    public ?ResolveInfo $info = null;

    #[Query,Paginate(Entry::class)]
    public function entries(ResolveInfo $info, int $start = 1): array
    {
        $this->info = $info;
        return [new Entry($start), new Entry($start + 1), new Entry($start + 2)];
    }
}

final class FeaturesTest extends TestCase
{
    private Feed $feed;
    private Server $server;
    private array $loads = [];

    protected function setUp(): void
    {
        $this->feed = new Feed();
        $this->server = Engine::configure(new Server(), function (Relation $r, array $keys) {
            $this->loads[] = $keys;
            return [new Entry(8, 1), new Entry(9, 1)];
        })->register($this->feed);
    }

    public function testFragmentsAndInfo(): void
    {
        $doc = <<<'GQL'
 fragment Rows on Entry {id path}
 query A {__typename}
 query B($yes:Boolean!){
   feed:entries(limit:2) {
     items { ...Rows @include(if:$yes) ... on Entry {alias:id} }
     items {id children @skip(if:true){id}}
     total
   }
 }
 GQL;
        $result = $this->server->execute($doc, ['yes' => true], 'B');
        self::assertSame(['data' => ['feed' => ['items' => [['id' => 1, 'path' => 'feed.items.0.path', 'alias' => 1], ['id' => 2, 'path' => 'feed.items.1.path', 'alias' => 2]], 'total' => 3]]], $result->toArray());
        self::assertSame([], $this->loads);
        self::assertTrue($this->feed->info->hasField('items.id'));
        self::assertFalse($this->feed->info->hasField('items.children'));
        self::assertSame('entries', $this->feed->info->fieldName());
        self::assertSame('Query', $this->feed->info->parentType());
        self::assertSame('EntryPaginator!', $this->feed->info->returnType());
    }

    public function testPageAndBatch(): void
    {
        $r = $this->server->execute('{entries(limit:2){items{id children{id}} page perPage lastPage hasMore total}}');
        self::assertSame(['data' => ['entries' => ['items' => [['id' => 1, 'children' => [['id' => 8], ['id' => 9]]], ['id' => 2, 'children' => []]], 'page' => 1, 'perPage' => 2, 'lastPage' => 2, 'hasMore' => true, 'total' => 3]]], $r->toArray());
        self::assertSame([[1, 2]], $this->loads);
        self::assertSame(['entries' => ['items' => [['id' => 7]]]], $this->server->execute('{entries(start:5,page:2,limit:2){items{id}}}')->data);
    }

    public function testMissingKeysAndAliasesAreCachedWithinOneExecution(): void
    {
        $query = '{entries(limit:2){items{children{id} again:children{id}}}}';
        foreach ([1, 2] as $count) {
            $result = $this->server->execute($query);
            self::assertSame([], $result->errors);
            self::assertSame([], $result->data['entries']['items'][1]['again']);
            self::assertSame(array_fill(0, $count, [1, 2]), $this->loads);
        }
    }

    public function testNestedToOneUsesContextAndSkipsNullKeys(): void
    {
        $loads = [];
        $server = Engine::configure(new Server(), function (Relation $r, array $keys, $context) use (&$loads) {
            $loads[] = [$r->name, $keys, $context];
            return $r->many ? [new Entry(8, 1), new Entry(9, 1)] : [new Entry(1)];
        })->register(new Feed());
        $result = $server->execute('{entries(limit:1){items{parent{id} children{parent{id}}}}}', context: 'tenant');
        self::assertSame(['data' => ['entries' => ['items' => [[
            'parent' => null, 'children' => array_fill(0, 2, ['parent' => ['id' => 1]]),
        ]]]]], $result->toArray());
        self::assertSame([['children', [1], 'tenant'], ['parent', [1], 'tenant']], $loads);
    }

    public function testPageLoadsOnlyRequestedData(): void
    {
        $query = new class implements \IteratorAggregate, \Countable {
            public int $counts = 0;
            public int $reads = 0;

            public function count(): int
            {
                ++$this->counts;
                return 3;
            }

            public function offset(int $offset): self
            {
                return $this;
            }

            public function limit(int $limit): self
            {
                return $this;
            }

            public function getIterator(): \Traversable
            {
                ++$this->reads;
                yield new Entry(1);
            }
        };
        $controller = new class ($query) {
            public function __construct(private iterable $query) {}

            #[Query, Paginate(Entry::class)]
            public function results(): iterable
            {
                return $this->query;
            }
        };
        $server = Engine::configure(new Server())->register($controller);
        self::assertSame(['results' => ['total' => 3, 'lastPage' => 1]], $server->execute('{results{total lastPage}}')->data);
        self::assertSame([1, 0], [$query->counts, $query->reads]);
        self::assertFalse($server->execute('{results{items{id} other:items{id}}}')->hasErrors());
        self::assertSame([1, 1], [$query->counts, $query->reads]);
    }

    public function testIntrospection(): void
    {
        $r = $this->server->execute('{__schema{queryType{name} mutationType{name} directives{name}} __type(name:"Entry"){kind fields(includeDeprecated:true){name type{kind ofType{name}} args{name}}} missed:__type(name:"Missing"){name}}');
        self::assertSame([], $r->errors);
        self::assertNull($r->data['missed']);
        self::assertSame(['queryType' => ['name' => 'Query'], 'mutationType' => null, 'directives' => [
            ['name' => 'skip'], ['name' => 'include'], ['name' => 'deprecated'], ['name' => 'oneOf'],
        ]], $r->data['__schema']);
        self::assertSame('OBJECT', $r->data['__type']['kind']);
        $fields = array_column($r->data['__type']['fields'], null, 'name');
        self::assertSame(['kind' => 'NON_NULL', 'ofType' => ['name' => 'Int']], $fields['id']['type']);
        self::assertSame([], $fields['path']['args']);
    }

    public function testLimits(): void
    {
        $server = Engine::configure(new Server(maxDepth: 2, maxComplexity: 4, introspection: false))->register($this->feed);
        self::assertTrue($server->execute('{entries{items{id}}}')->hasErrors());
        self::assertTrue($server->execute('{entries{page perPage total lastPage}}')->hasErrors());
        self::assertTrue($server->execute('{__schema{queryType{name}}}')->hasErrors());
        self::assertNull($this->feed->info);
        self::assertSame(['entries' => ['page' => 1]], $server->execute('{entries{...P}} fragment P on EntryPaginator {page}')->data);
    }

    public function testEmptyObject(): void
    {
        self::assertSame('{"data":{}}', $this->server->execute('{entries @skip(if:true){total}}')->toJson());
    }

    public static function invalid(): iterable
    {
        foreach (['{...A} fragment A on Query{...A}', '{...Bad}', '{...on Entry{id}}', '{entries(limit:101){total}}', '{entries(page:0){total}}', '{entries @include(if:1){total}}', '{entries @skip(if:true){oops}}', '{entries{a:total a:page}}', '{entries{items{...A}}} fragment A on Entry{children{...A}}', 'query A{__typename} query B{__typename}'] as $query) {
            yield [$query];
        }
    }

    #[DataProvider('invalid')]
    public function testInvalid(string $query): void
    {
        self::assertTrue($this->server->execute($query)->hasErrors());
        self::assertNull($this->feed->info);
    }

    public function testCachedPaginationAndRelations(): void
    {
        $server = Engine::configure(new Server())->register(new Feed());
        $file = tempnam(sys_get_temp_dir(), 'gql');
        try {
            $server->compile($file);
            $loaded = Engine::configure(new Server(), fn() => [new Entry(4, 1)])->register(new Feed())->load($file);
            self::assertSame(['data' => ['entries' => ['items' => [['id' => 1, 'children' => [['id' => 4]]]]]]], $loaded->execute('{entries(limit:1){items{id children{id}}}}')->toArray());
        } finally {
            unlink($file);
        }
    }
}
