<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAccount;
use App\Models\AdminLoginLog;
use App\Support\AdminPage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function showLogin()
    {
        return AdminPage::render('AdminLogin');
    }

    public function login(Request $request)
    {
        $data = $request->validate([
            'login_id' => ['required', 'string', 'max:50'],
            'password' => ['required', 'string', 'max:100'],
        ], [
            'login_id.required' => '관리자 아이디를 입력해 주세요.',
            'password.required' => '비밀번호를 입력해 주세요.',
        ]);

        $admin = AdminAccount::query()->where('login_id', $data['login_id'])->first();

        if ($admin && $admin->status !== 'ACTIVE') {
            $this->log($request, $admin, $data['login_id'], false, '잠긴 계정');
            throw ValidationException::withMessages(['login_id' => '잠긴 계정입니다. 최고 관리자에게 잠금 해제를 요청해 주세요.']);
        }

        if (! $admin || ! Hash::check($data['password'], $admin->password_hash)) {
            if ($admin) {
                $admin->failed_logins++;
                if ($admin->failed_logins >= AdminAccount::MAX_FAILED_LOGINS) {
                    $admin->status = 'LOCKED';
                    $admin->locked_at = now();
                }
                $admin->save();
            }
            $this->log($request, $admin, $data['login_id'], false, '아이디 또는 비밀번호 불일치');

            $left = $admin && $admin->status === 'ACTIVE' ? AdminAccount::MAX_FAILED_LOGINS - $admin->failed_logins : null;
            throw ValidationException::withMessages(['login_id' => $admin && $admin->status === 'LOCKED'
                ? '비밀번호를 '.AdminAccount::MAX_FAILED_LOGINS.'번 틀려 계정이 잠겼습니다. 최고 관리자에게 문의해 주세요.'
                : '아이디 또는 비밀번호가 맞지 않습니다.'.($left !== null ? " (남은 시도 {$left}회)" : '')]);
        }

        $admin->forceFill(['failed_logins' => 0, 'last_login_at' => now()])->save();
        Auth::guard('admin')->login($admin);
        $request->session()->regenerate();
        $this->log($request, $admin, $admin->login_id, true, null);

        return response()->json(['redirect' => route('admin.home')]);
    }

    public function logout(Request $request)
    {
        AdminLoginLog::query()
            ->where('session_id', $request->session()->getId())
            ->whereNull('logged_out_at')
            ->update(['logged_out_at' => now()]);

        Auth::guard('admin')->logout();
        $request->session()->regenerateToken();

        return response()->json(['redirect' => route('admin.login')]);
    }

    private function log(Request $request, ?AdminAccount $admin, string $loginId, bool $success, ?string $reason): void
    {
        AdminLoginLog::query()->create([
            'admin_account_id' => $admin?->id,
            'login_id' => $loginId,
            'success' => $success,
            'failure_reason' => $reason,
            'session_id' => $request->session()->getId(),
            'ip_address' => $request->ip(),
            'device' => mb_substr((string) $request->userAgent(), 0, 200),
        ]);
    }
}
