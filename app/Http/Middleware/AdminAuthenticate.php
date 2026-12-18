<?php

namespace App\Http\Middleware;

use App\Models\AdminLoginLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AdminAuthenticate
{
    /** 로그인 + 계정 상태 + 메뉴 권한을 확인한다. 사용: admin.auth 또는 admin.auth:orders */
    public function handle(Request $request, Closure $next, ?string $permission = null)
    {
        $guard = Auth::guard('admin');
        $admin = $guard->user();

        if (! $admin) {
            return $this->deny($request, '로그인이 필요합니다.', 401);
        }

        if ($admin->status !== 'ACTIVE') {
            $guard->logout();

            return $this->deny($request, '잠기거나 사용할 수 없는 계정입니다.', 401);
        }

        $revoked = AdminLoginLog::query()
            ->where('session_id', $request->session()->getId())
            ->whereNotNull('revoked_at')
            ->exists();
        if ($revoked) {
            $guard->logout();

            return $this->deny($request, '다른 기기에서 로그아웃 처리되었습니다. 다시 로그인해 주세요.', 401);
        }

        if ($permission !== null && ! $admin->canUse($permission)) {
            if ($request->expectsJson()) {
                return response()->json(['message' => '이 메뉴를 쓸 권한이 없습니다.'], 403);
            }
            abort(403, '이 메뉴를 쓸 권한이 없습니다.');
        }

        return $next($request);
    }

    private function deny(Request $request, string $message, int $status)
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message], $status);
        }

        return redirect()->route('admin.login');
    }
}
