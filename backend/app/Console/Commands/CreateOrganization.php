<?php

namespace App\Console\Commands;

use App\Actions\Organizations\CreateOrganization as CreateOrganizationAction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/** Onboarding de uma nova barbearia (Etapa 1 não tem cadastro público). */
final class CreateOrganization extends Command
{
    protected $signature = 'barbervix:create-organization
        {name : Nome da barbearia/organização}
        {--owner-name= : Nome do proprietário}
        {--owner-email= : E-mail de acesso do proprietário}';

    protected $description = 'Cria uma organização, seus perfis padrão e o proprietário.';

    public function handle(CreateOrganizationAction $create): int
    {
        $data = [
            'name' => $this->argument('name'),
            'owner_name' => $this->option('owner-name') ?? $this->ask('Nome do proprietário'),
            'owner_email' => $this->option('owner-email') ?? $this->ask('E-mail do proprietário'),
        ];

        $validator = Validator::make($data, [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'owner_name' => ['required', 'string', 'min:2', 'max:120'],
            'owner_email' => ['required', 'email:rfc', 'max:254'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $result = $create($data['name'], $data['owner_name'], $data['owner_email']);

        $this->info("Organização criada: {$result['organization']->name} ({$result['organization']->id})");

        if ($result['temporary_password']) {
            $this->warn('Senha provisória do proprietário (exibida só agora; troca obrigatória no 1º acesso):');
            $this->line($result['temporary_password']);
        } else {
            $this->info('O e-mail já tinha acesso ao BarberVix: o proprietário usa a senha atual.');
        }

        return self::SUCCESS;
    }
}
