<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class CreateOwnerCommand extends Command
{
    protected $signature = 'rajahemat:create-owner
                            {email : Email login pemilik dashboard}
                            {--name=Pemilik Rajahemat : Nama tampilan pemilik}
                            {--password= : Kata sandi (minimal 10 karakter; akan diminta jika dikosongkan)}';

    protected $description = 'Buat atau perbarui akun pemilik tunggal untuk dashboard privat Rajahemat';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $name = trim((string) $this->option('name')) ?: 'Pemilik Rajahemat';
        $password = (string) ($this->option('password') ?: $this->secret('Kata sandi pemilik (min. 10 karakter)'));

        $validator = Validator::make(
            ['email' => $email, 'name' => $name, 'password' => $password],
            [
                'email' => ['required', 'email', 'max:255'],
                'name' => ['required', 'string', 'max:120'],
                'password' => ['required', 'string', 'min:10'],
            ]
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $err) {
                $this->error($err);
            }

            return self::FAILURE;
        }

        $owner = User::updateOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'password' => Hash::make($password),
            ]
        );

        $this->info("Akun pemilik siap digunakan: {$owner->email}");

        return self::SUCCESS;
    }
}
