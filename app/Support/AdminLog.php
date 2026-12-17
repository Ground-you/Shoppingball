<?php

namespace App\Support;

use App\Models\AdminActivityLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class AdminLog
{
    /** 관리자가 한 일을 활동 기록에 남긴다. */
    public static function record(string $category, string $action, Model|array|null $target = null, ?string $detail = null, ?string $reason = null): void
    {
        $admin = Auth::guard('admin')->user();

        [$type, $id] = match (true) {
            $target instanceof Model => [class_basename($target), $target->getKey()],
            is_array($target) => [$target[0] ?? null, $target[1] ?? null],
            default => [null, null],
        };

        AdminActivityLog::query()->create([
            'admin_account_id' => $admin?->id,
            'admin_name' => $admin?->admin_name,
            'category' => $category,
            'action' => $action,
            'target_type' => $type,
            'target_id' => $id,
            'detail' => $detail,
            'reason' => $reason !== null ? mb_substr($reason, 0, 200) : null,
            'ip_address' => request()?->ip(),
        ]);
    }

    /** 요청에서 작업 사유를 꺼낸다. */
    public static function reason(): ?string
    {
        $reason = trim((string) request()->input('_reason', ''));

        return $reason === '' ? null : $reason;
    }
}
