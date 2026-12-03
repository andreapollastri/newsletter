<?php

namespace App\Console\Commands\Newsletter;

use App\Models\User;
use App\Support\Permissions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Spatie\Permission\Models\Role;

use function Laravel\Prompts\password;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

class MakeUser extends Command
{
    protected $signature = 'newsletter:make-user
        {--name= : Full name}
        {--email= : Email address}
        {--password= : Password (asked for when omitted)}
        {--role= : Role name (the first account is always an Administrator)}';

    protected $description = 'Create a user who can sign in to Newsletter';

    public function handle(): int
    {
        $first = User::query()->doesntExist();

        $name = $this->option('name') ?: text('Name', required: true);
        $email = $this->option('email') ?: text('Email', required: true);
        $password = $this->option('password') ?: password('Password', required: true);
        $role = $first
            ? Permissions::ADMINISTRATOR
            : ($this->option('role') ?: select('Role', Role::query()->orderBy('id')->pluck('name')->all(), Permissions::EDITOR));

        $validator = Validator::make(compact('name', 'email', 'password', 'role'), [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', Password::min(8)],
            'role' => ['required', 'exists:roles,name'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->components->error($error);
            }

            return self::FAILURE;
        }

        $user = new User(['name' => $name, 'email' => $email, 'password' => $password]);
        $user->email_verified_at = now();
        $user->save();
        $user->assignSingleRole($role);

        $this->components->info("{$user->email} can now sign in as {$role}.");

        return self::SUCCESS;
    }
}
