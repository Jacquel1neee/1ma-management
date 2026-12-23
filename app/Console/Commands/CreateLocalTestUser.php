<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class CreateLocalTestUser extends Command
{
    protected $signature = '1ma:create-test-user';

    protected $description = 'Create a local development test account';

    public function handle(): int
    {
        if (! app()->environment('local')) {
            $this->error('This command is only available locally.');

            return self::FAILURE;
        }

        $name = $this->ask('Name', '1MA Developer');

        $email = strtolower(trim(
            $this->ask('Email', 'developer@1ma.test')
        ));

        if (User::where('email', $email)->exists()) {
            $this->error('This email already exists.');

            return self::FAILURE;
        }

        $password = $this->secret('Password (minimum 12 characters)');

        $confirmation = $this->secret('Confirm password');

        $validator = Validator::make([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $confirmation,
        ], [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $user = User::create([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($password),
        ]);

        $this->info('Test account created successfully.');
        $this->line('User ID: '.$user->id);
        $this->line('Email: '.$user->email);

        return self::SUCCESS;
    }
}
