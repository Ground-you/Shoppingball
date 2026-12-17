<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class VerificationCode
{
    public static function send(string $email, string $purpose, string $title, string $body): void
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        DB::table('verification_codes')->insert([
            'channel' => 'email',
            'target' => mb_strtolower($email),
            'purpose' => $purpose,
            'code' => $code,
            'expires_at' => now()->addMinutes(10),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Mail::raw($body."\n\n인증번호: {$code}\n10분 안에 입력해 주세요.", function ($message) use ($email, $title) {
            $message->to($email)->subject($title);
        });
    }

    public static function check(string $email, string $purpose, string $code): void
    {
        $row = DB::table('verification_codes')
            ->where('target', mb_strtolower($email))
            ->where('purpose', $purpose)
            ->where('code', $code)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();

        if (! $row) {
            throw ValidationException::withMessages(['code' => '인증번호가 맞지 않거나 시간이 지났습니다.']);
        }

        DB::table('verification_codes')->where('id', $row->id)->update(['used_at' => now()]);
    }
}
