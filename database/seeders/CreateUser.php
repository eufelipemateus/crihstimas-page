<?php

namespace Database\Seeders;

use App\Models\Admin;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class CreateUser extends Seeder
{
    public function run(): void
    {
        $email = mb_strtolower(trim((string) env('ADMIN_EMAIL')));
        $password = (string) env('ADMIN_PASSWORD');

        $validator = Validator::make(
            ['email' => $email, 'password' => $password],
            [
                'email' => 'required|email:rfc|max:254',
                'password' => 'required|string|min:12|max:72',
            ],
        );

        if ($validator->fails()) {
            throw new \RuntimeException('Defina ADMIN_EMAIL válido e ADMIN_PASSWORD com 12 a 72 caracteres no .env.');
        }

        Admin::firstOrCreate(
            ['email' => $email],
            ['password' => Hash::make($password)],
        );
    }
}
