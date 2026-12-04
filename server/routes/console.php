<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

Artisan::command('chronos:user {email} {name}', function () {
    $email = mb_strtolower(trim($this->argument('email')));
    $name = trim($this->argument('name'));
    if (validator(['email' => $email, 'name' => $name],
        ['email' => 'required|email|max:254', 'name' => 'required|string|max:150'])->fails()) {
        $this->error('Укажите корректные имя и email.');

        return 1;
    }
    $password = $this->secret('Пароль новой учётной записи (12–72 байта)');
    if (!is_string($password) || strlen($password) < 12 || strlen($password) > 72) {
        $this->error('Пароль должен занимать от 12 до 72 байт.');

        return 1;
    }
    $id = (string) Str::uuid();
    $hash = Hash::driver('bcrypt')->make($password, ['rounds' => max(12, (int) config('hashing.bcrypt.rounds'))]);
    if (DB::table('users')->insertOrIgnore(['id' => $id, 'name' => $name, 'email' => $email, 'password' => $hash]) !== 1) {
        $this->error('Этот email уже зарегистрирован.');

        return 1;
    }
    $this->info('Учётная запись создана. Пользователь может принять приглашение.');

    return 0;
})->purpose('Зарегистрировать учётную запись для принятия приглашения');
