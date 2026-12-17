<?php

namespace App\Console\Commands;

use App\Models\AdminAccount;
use Illuminate\Console\Command;

class CreateAdmin extends Command
{
    protected $signature = 'admin:create {login_id : 로그인 아이디} {--name= : 이름} {--email= : 이메일}';

    protected $description = '최고 관리자 계정을 만든다. 비밀번호는 실행 중에 입력한다.';

    public function handle(): int
    {
        $loginId = (string) $this->argument('login_id');

        if (AdminAccount::query()->where('login_id', $loginId)->exists()) {
            $this->error('이미 있는 아이디입니다. 비밀번호를 잊었다면 관리자 화면에서 초기화하세요.');

            return self::FAILURE;
        }

        $password = (string) $this->secret('비밀번호 (8자 이상, 영문 대문자와 특수문자 포함)');
        if (strlen($password) < 8 || ! preg_match('/^(?=.*[A-Z])(?=.*[^A-Za-z0-9]).+$/', $password)) {
            $this->error('비밀번호가 규칙에 맞지 않습니다.');

            return self::FAILURE;
        }
        if ($password !== (string) $this->secret('비밀번호 다시 입력')) {
            $this->error('두 번 입력한 비밀번호가 다릅니다.');

            return self::FAILURE;
        }

        AdminAccount::query()->create([
            'login_id' => $loginId,
            'password_hash' => $password,
            'admin_name' => $this->option('name') ?: $loginId,
            'email' => $this->option('email') ?: $loginId.'@ccuppang.local',
            'role' => 'SUPER',
            'status' => 'ACTIVE',
            'password_changed_at' => now(),
        ]);

        $this->info("최고 관리자 '{$loginId}' 계정을 만들었습니다. /admin/login 에서 로그인하세요.");

        return self::SUCCESS;
    }
}
