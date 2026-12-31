<?php

declare(strict_types=1);

namespace Examples;

use GraphQL\Attribute\{Field, Input, Mutation, Query, Type, UseInputType};
use GraphQL\Exception\UserError;
use Light\GraphQL\Server;

require dirname(__DIR__) . '/vendor/autoload.php';

#[Input(name: 'CreateContactInput', default: true)]
#[Input(name: 'UpdateContactInput', partial: true)]
final class ContactInput
{
    #[Field(for: 'CreateContactInput')]
    public string $email;

    #[Field]
    public string $name;

    #[Field]
    public ?string $phone;
}

#[Type]
final class Contact
{
    public function __construct(
        #[Field] public readonly string $email,
        #[Field] public string $name,
        #[Field] public ?string $phone,
    ) {}
}

final class Contacts
{
    private ?Contact $contact = null;

    #[Query]
    public function contact(): ?Contact
    {
        return $this->contact;
    }

    #[Mutation]
    public function createContact(ContactInput $data): Contact
    {
        return $this->contact = new Contact($data->email, $data->name, $data->phone ?? null);
    }

    #[Mutation]
    public function updateContact(#[UseInputType(inputType: 'UpdateContactInput')] ContactInput $data): Contact
    {
        $contact = $this->contact ?? throw new UserError('Create a contact first.');
        foreach (get_object_vars($data) as $field => $value) {
            $contact->$field = $value;
        }
        return $contact;
    }
}

$server = (new Server())->registerController(Contacts::class);
$result = $server->executeQuery(<<<'GRAPHQL'
    mutation Contacts($patch: UpdateContactInput!) {
      createContact(data: {email: "ada@example.org", name: "Ada", phone: "1234"}) { email name phone }
      updateContact(data: $patch) { email name phone }
    }
    GRAPHQL, ['patch' => ['phone' => null]]);
echo $result->toJson(), PHP_EOL;
