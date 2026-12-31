<?php

declare(strict_types=1);

namespace Tests\Inputs;

use GraphQL\Attribute\{Field, Input, ListOf, Mutation, Query, UseInputType};
use Laminas\Diactoros\ServerRequest;
use Light\Db\{Database, Model};
use Light\GraphQL\Attribute\{LoadModel, Logged, Security};
use Light\GraphQL\Security\AuthenticationInterface;
use Light\GraphQL\{Engine, Server};
use PHPUnit\Framework\TestCase;
use Tests\Inputs\Preference as Setting;

#[Input]
final class Preference
{
    #[Field]
    public string $key;

    #[Field]
    public bool $enabled;
}

#[Input]
final class OptionsInput
{
    #[Field]
    /** @var string[]|null */
    public ?array $choices = null;

    /** @var mixed[] */
    #[Field]
    public array $values;

    #[Field(inputType: 'mixed')]
    public mixed $customFields = null;

    /** @var int[] */
    #[Field, ListOf('string')]
    public array $explicit = [];
}

#[Input(name: 'CreateUserInput', default: true)]
#[Input(name: 'UpdateUserInput', partial: true)]
#[Input(name: 'UpdateMyInput', partial: true)]
final class User
{
    #[Field(for: ['CreateUserInput', 'UpdateUserInput'])]
    public string $username;

    #[Field(for: 'CreateUserInput')]
    public string $password;

    #[Field]
    public ?string $phone;

    #[Field(for: 'CreateUserInput')]
    /** @var string[] */
    public array $roles = [];
}

final class Favorite extends Model {}

#[Input(partial: true)]
final class Preferences
{
    /** @var string[] */
    #[Field]
    public array $tags = [];

    #[Field]
    public mixed $settings = null;
}

#[Input('NewFavorite', default: true), Input('UpdateFavorite', partial: true)]
final class FavoriteInput
{
    #[Field(for: 'NewFavorite')]
    public string $path;

    #[Field]
    public ?string $icon;

    #[Field]
    public string $label = 'New favorite';

    #[Field]
    public int $sequence;
}

final class InputController
{
    public array $received = [];

    #[Query]
    public function ready(): bool { return true; }

    #[Mutation]
    public function addUser(User $data): bool
    {
        $this->received[] = $data;
        return true;
    }

    #[Mutation]
    public function updateUser(#[UseInputType(inputType: 'UpdateUserInput')] User $data): bool
    {
        $this->received[] = $data;
        return true;
    }

    #[Mutation]
    public function updateMy(#[UseInputType(inputType: 'UpdateMyInput')] User $data): bool
    {
        $this->received[] = $data;
        return true;
    }

    /** @param Setting[] $fields */
    #[Mutation]
    public function preferences(array $fields, OptionsInput $options): bool
    {
        $this->received = [$fields, $options];
        return true;
    }
}

final class InputMappingTest extends TestCase
{
    public function testFrameworkStyleMutationsOverHttp(): void
    {
        $server = (new Server())->registerController($controller = new InputController());
        $request = (new ServerRequest())->withParsedBody([
            'query' => 'mutation Save($a:CreateUserInput!,$b:UpdateUserInput!,$c:UpdateMyInput!){
                addUser(data:$a) updateUser(data:$b) updateMy(data:$c)
            }',
            'variables' => [
                'a' => ['username' => 'jo', 'password' => 'test', 'roles' => ['reader']],
                'b' => ['username' => 'sam'],
                'c' => ['phone' => null],
            ],
        ]);
        $result = json_decode((string) $server->handle($request)->getBody(), true);
        self::assertSame(['data' => ['addUser' => true, 'updateUser' => true, 'updateMy' => true]], $result);
        [$create, $update, $me] = $controller->received;
        self::assertSame(['reader'], $create->roles);
        self::assertSame(['username' => 'sam'], get_object_vars($update));
        self::assertSame(['phone' => null], get_object_vars($me));
        foreach (['addUser(data:{password:"x"})', 'updateMy(data:{username:"x"})', 'updateUser(data:{roles:[]})'] as $bad) {
            self::assertTrue($server->executeQuery("mutation { $bad }")->hasErrors());
        }
        self::assertCount(3, $controller->received);
    }

    public function testImportedListItemsAndStructuredInputsWithCachedSchema(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'light-input');
        try {
            $compiler = (new Server())->registerController(InputController::class);
            $compiler->getEngine()->compile($file);
            $server = (new Server())->registerController($controller = new InputController());
            $server->getEngine()->load($file);
            $sdl = $server->getEngine()->schema()->toSDL();
            self::assertStringContainsString('fields: [PreferenceInput!]!, options: OptionsInput!', $sdl);
            self::assertStringContainsString('choices: [String!]', $sdl);
            self::assertStringContainsString('explicit: [String!]! = []', $sdl);
            $query = 'mutation { preferences(fields:[{key:"x",enabled:false}], options:{
                choices:["a"], values:[{language:"en",value:"Hello"}], explicit:["v"],
                customFields:{x:[1,false,null,{nested:"ok"}]}
            }) }';
            self::assertSame(['data' => ['preferences' => true]], $server->executeQuery($query)->toArray());
            [$fields, $options] = $controller->received;
            self::assertInstanceOf(Preference::class, $fields[0]);
            self::assertFalse($fields[0]->enabled);
            self::assertSame([['language' => 'en', 'value' => 'Hello']], $options->values);
            self::assertSame(['x' => [1, false, null, ['nested' => 'ok']]], $options->customFields);
            $vars = ['input' => ['values' => [1, true], 'customFields' => ['input' => ['variable' => 'literal']]]];
            $query = 'mutation ($input: OptionsInput!) { preferences(fields:[],options:$input) }';
            self::assertSame(['preferences' => true], $server->executeQuery($query, $vars)->data);
            self::assertSame($vars['input']['customFields'], $controller->received[1]->customFields);
            self::assertTrue($server->executeQuery($query, ['input' => ['values' => [new \stdClass()]]])->hasErrors());
        } finally {
            unlink($file);
        }
    }

    public function testStructuredInputCountsTowardsTheConfiguredBudget(): void
    {
        $server = (new Server(engine: new \GraphQL\Server(maxInputNodes: 5)))->registerController($controller = new InputController());
        $result = $server->executeQuery('mutation {preferences(fields:[],options:{values:[],customFields:{a:[1,2,3]}})}');
        self::assertSame('Input too large', $result->errors[0]['message']);
        self::assertSame([], $controller->received);
    }

    public function testPartialInputsWithLightNamingPhpDocAndMixedValues(): void
    {
        $server = (new Server())->registerController(new class {
            #[Query]
            public function preview(Preferences $patch): mixed { return get_object_vars($patch); }
        });
        $sdl = $server->getEngine()->schema()->toSDL();
        self::assertStringContainsString("input PreferencesInput {\n  tags: [String!]\n  settings: mixed\n}", $sdl);
        $query = 'query($p:PreferencesInput!){preview(patch:$p)}';
        foreach ([[], ['settings' => null], ['settings' => ['flag' => false]], ['tags' => []]] as $patch) {
            self::assertSame(['data' => ['preview' => $patch]], $server->executeQuery($query, ['p' => $patch])->toArray());
        }
        self::assertTrue($server->executeQuery($query, ['p' => ['tags' => null]])->hasErrors());
        self::assertTrue($server->executeQuery($query, ['p' => ['tags' => [null]]])->hasErrors());
    }

    public function testPartialUpdateBindsOnlyProvidedValuesAfterModelAuthorization(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Requires pdo_sqlite');
        }
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE Favorite(id INTEGER PRIMARY KEY, owner INTEGER, path TEXT, icon TEXT, label TEXT, sequence INTEGER)');
        $pdo->exec("INSERT INTO Favorite VALUES(1,7,'/old','star','First',5),(2,8,'/other','heart','Second',7)");
        $server = new Server(engine: Engine::database(new Database($pdo)));
        $server->registerController(new class {
            #[Query]
            public function ready(): bool { return true; }

            #[Mutation, Logged, Security('record.owner == user.id and data.sequence >= 0', failWith: false)]
            public function updateFavorite(
                #[LoadModel] Favorite $record,
                #[UseInputType('UpdateFavorite')] FavoriteInput $data,
            ): bool {
                $record->bind(get_object_vars($data));
                $record->save();
                return true;
            }
        });
        $server->setAuthentication(new class implements AuthenticationInterface {
            public function isLogged(): bool { return true; }
            public function getUser(): object { return (object) ['id' => 7]; }
        });
        $query = 'mutation Save($id:Int!, $data:UpdateFavorite!) { updateFavorite(id:$id,data:$data) }';
        $patch = ['icon' => null, 'sequence' => 0];
        self::assertTrue($server->executeQuery($query, ['id' => 1, 'data' => ['path' => '/new']])->hasErrors());
        self::assertSame(['updateFavorite' => false], $server->executeQuery($query, ['id' => 2, 'data' => $patch])->data);
        self::assertSame(['updateFavorite' => false], $server->executeQuery($query, ['id' => 1, 'data' => ['sequence' => -1]])->data);
        self::assertSame(['updateFavorite' => true], $server->executeQuery($query, ['id' => 1, 'data' => $patch])->data);
        self::assertSame([
            ['/old', null, 'First', 0],
            ['/other', 'heart', 'Second', 7],
        ], $pdo->query('SELECT path,icon,label,sequence FROM Favorite ORDER BY id')->fetchAll(\PDO::FETCH_NUM));
    }

    public function testMissingUseInputTypeImportCannotSilentlyChooseCreate(): void
    {
        $server = (new Server())->registerController(new class {
            #[Query]
            public function test(#[\Missing\UseInputType('UpdateMyInput')] User $data): bool
            {
                return true;
            }
        });
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Unresolved attribute Missing\UseInputType');
        $server->getEngine()->schema();
    }
}
