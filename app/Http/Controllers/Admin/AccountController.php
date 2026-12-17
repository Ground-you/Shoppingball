<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAccount;
use App\Models\AdminLoginLog;
use App\Support\AdminLog;
use App\Support\AdminPage;
use App\Support\BuyerInput;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AccountController extends Controller
{
    private const PASSWORD_MESSAGES = [
        'password.required' => '비밀번호를 입력해 주세요.',
        'password.min' => '비밀번호는 8자 이상이어야 합니다.',
        'password.regex' => '비밀번호에는 영문 대문자와 특수문자가 각각 1개 이상 들어가야 합니다.',
        'password.confirmed' => '비밀번호 확인이 맞지 않습니다.',
    ];

    /** 관리자 계정 목록 (최고 관리자만) */
    public function index(Request $request)
    {
        $keyword = trim($request->string('q')->toString());
        $query = AdminAccount::query()->orderBy('id');
        if ($keyword !== '') {
            $query->where(fn ($q) => $q->where('login_id', 'like', "%$keyword%")->orWhere('admin_name', 'like', "%$keyword%")->orWhere('email', 'like', "%$keyword%"));
        }

        $permissionOptions = collect(AdminAccount::PERMISSIONS)->except('accounts')
            ->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values()->all();
        $me = Auth::guard('admin')->user();

        $list = AdminPage::paginate($query, function (AdminAccount $admin) use ($permissionOptions, $me) {
            $self = $admin->id === $me->id;
            $actions = [[
                'label' => '수정', 'url' => "/admin/accounts/{$admin->id}", 'reason' => true,
                'fields' => [
                    ['name' => 'admin_name', 'label' => '이름', 'value' => $admin->admin_name, 'required' => true],
                    ['name' => 'email', 'label' => '이메일', 'type' => 'email', 'value' => $admin->email, 'required' => true],
                    ['name' => 'role', 'label' => '역할', 'type' => 'select', 'value' => $admin->role, 'options' => [['value' => 'MANAGER', 'label' => '일반 관리자'], ['value' => 'SUPER', 'label' => '최고 관리자']]],
                    ['name' => 'permissions', 'label' => '사용할 수 있는 메뉴 (일반 관리자)', 'type' => 'checks', 'value' => (array) $admin->permissions, 'options' => $permissionOptions],
                ],
            ], [
                'label' => '비밀번호 초기화', 'url' => "/admin/accounts/{$admin->id}/password", 'reason' => true,
                'fields' => [['name' => 'password', 'label' => '새 비밀번호', 'type' => 'password', 'required' => true, 'placeholder' => '8자 이상, 대문자와 특수문자 포함']],
            ]];
            if (! $self) {
                $actions[] = $admin->status === 'ACTIVE'
                    ? ['label' => '잠금', 'url' => "/admin/accounts/{$admin->id}/lock", 'reason' => true, 'confirm' => '이 계정을 잠가 로그인하지 못하게 합니다.']
                    : ['label' => '잠금 해제', 'url' => "/admin/accounts/{$admin->id}/unlock", 'reason' => true, 'confirm' => '이 계정의 잠금을 풉니다.'];
                $actions[] = ['label' => '삭제', 'url' => "/admin/accounts/{$admin->id}/delete", 'reason' => true, 'danger' => true, 'confirm' => '이 관리자 계정을 삭제합니다. 활동 기록은 남습니다.'];
            }

            return [
                'id' => $admin->id,
                'login_id' => $admin->login_id,
                'admin_name' => $admin->admin_name.($self ? ' (나)' : ''),
                'email' => $admin->email,
                'role' => $admin->roleLabel(),
                'permissions' => $admin->isSuper() ? '전체' : (collect($admin->allowed())->map(fn ($key) => AdminAccount::PERMISSIONS[$key])->implode(', ') ?: '없음'),
                'status' => AdminPage::badge($admin->status === 'ACTIVE' ? '사용 중' : '잠김', $admin->status === 'ACTIVE' ? 'ok' : 'bad'),
                'last_login_at' => AdminPage::date($admin->last_login_at) ?? '로그인 기록 없음',
                '_actions' => $actions,
            ];
        });

        return AdminPage::render('AdminList', [
            'section' => 'accounts',
            'title' => '관리자 계정',
            'subtitle' => '계정 추가·수정·잠금·삭제와 메뉴별 권한을 관리합니다. 최고 관리자만 볼 수 있습니다.',
            'filters' => [['name' => 'q', 'label' => '검색', 'placeholder' => '아이디, 이름, 이메일']],
            'query' => ['q' => $keyword],
            'columns' => [
                ['key' => 'login_id', 'label' => '아이디'], ['key' => 'admin_name', 'label' => '이름'], ['key' => 'email', 'label' => '이메일'],
                ['key' => 'role', 'label' => '역할'], ['key' => 'permissions', 'label' => '메뉴 권한'], ['key' => 'status', 'label' => '상태', 'type' => 'badge'], ['key' => 'last_login_at', 'label' => '마지막 로그인'],
            ],
            'createAction' => [
                'label' => '관리자 추가', 'url' => '/admin/accounts', 'reason' => true,
                'fields' => [
                    ['name' => 'login_id', 'label' => '아이디', 'required' => true, 'placeholder' => '영문, 숫자, 밑줄 4~30자'],
                    ['name' => 'admin_name', 'label' => '이름', 'required' => true],
                    ['name' => 'email', 'label' => '이메일', 'type' => 'email', 'required' => true],
                    ['name' => 'password', 'label' => '초기 비밀번호', 'type' => 'password', 'required' => true, 'placeholder' => '8자 이상, 대문자와 특수문자 포함'],
                    ['name' => 'role', 'label' => '역할', 'type' => 'select', 'value' => 'MANAGER', 'options' => [['value' => 'MANAGER', 'label' => '일반 관리자'], ['value' => 'SUPER', 'label' => '최고 관리자']]],
                    ['name' => 'permissions', 'label' => '사용할 수 있는 메뉴 (일반 관리자)', 'type' => 'checks', 'options' => $permissionOptions],
                ],
            ],
        ] + $list);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'login_id' => ['required', 'string', 'min:4', 'max:30', 'regex:/^[a-zA-Z0-9_]+$/', Rule::unique('admin_accounts', 'login_id')],
            'admin_name' => ['required', 'string', 'min:2', 'max:50'],
            'email' => ['required', 'email:rfc', 'max:100', Rule::unique('admin_accounts', 'email')],
            'password' => BuyerInput::password(false),
            'role' => ['required', Rule::in(['SUPER', 'MANAGER'])],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => [Rule::in(array_keys(AdminAccount::PERMISSIONS))],
        ], self::PASSWORD_MESSAGES + [
            'login_id.regex' => '아이디는 영문, 숫자, 밑줄만 쓸 수 있습니다.',
            'login_id.unique' => '이미 쓰고 있는 아이디입니다.',
            'login_id.min' => '아이디는 4자 이상이어야 합니다.',
            'email.unique' => '이미 쓰고 있는 이메일입니다.',
        ]);

        $admin = AdminAccount::query()->create([
            'login_id' => $data['login_id'],
            'password_hash' => $data['password'],
            'admin_name' => $data['admin_name'],
            'email' => $data['email'],
            'role' => $data['role'],
            'permissions' => $this->cleanPermissions($data['permissions'] ?? []),
            'status' => 'ACTIVE',
            'password_changed_at' => now(),
        ]);
        AdminLog::record('ACCOUNT', '관리자 계정 추가', $admin, "{$admin->login_id} ({$admin->roleLabel()})", AdminLog::reason());

        return response()->json(['message' => '관리자를 추가했습니다.']);
    }

    public function update(Request $request, AdminAccount $account)
    {
        $data = $request->validate([
            'admin_name' => ['required', 'string', 'min:2', 'max:50'],
            'email' => ['required', 'email:rfc', 'max:100', Rule::unique('admin_accounts', 'email')->ignore($account->id)],
            'role' => ['required', Rule::in(['SUPER', 'MANAGER'])],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => [Rule::in(array_keys(AdminAccount::PERMISSIONS))],
        ], ['email.unique' => '이미 쓰고 있는 이메일입니다.']);

        if ($account->isSuper() && $data['role'] !== 'SUPER') {
            $this->guardLastSuper($account);
        }

        $before = "{$account->admin_name}/{$account->role}/".implode(',', (array) $account->permissions);
        $account->update([
            'admin_name' => $data['admin_name'],
            'email' => $data['email'],
            'role' => $data['role'],
            'permissions' => $this->cleanPermissions($data['permissions'] ?? []),
        ]);
        AdminLog::record('ACCOUNT', '관리자 계정·권한 수정', $account, "{$before} → {$account->admin_name}/{$account->role}/".implode(',', (array) $account->permissions), AdminLog::reason());

        return response()->json(['message' => '수정했습니다.']);
    }

    public function password(Request $request, AdminAccount $account)
    {
        $data = $request->validate(['password' => BuyerInput::password(false)], self::PASSWORD_MESSAGES);

        $account->update(['password_hash' => $data['password'], 'password_changed_at' => now(), 'failed_logins' => 0]);
        AdminLoginLog::query()->where('admin_account_id', $account->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        AdminLog::record('ACCOUNT', '관리자 비밀번호 초기화', $account, $account->login_id, AdminLog::reason());

        return response()->json(['message' => '비밀번호를 바꿨습니다.']);
    }

    public function lock(AdminAccount $account)
    {
        $this->notSelf($account);
        $this->guardLastSuper($account);
        $account->update(['status' => 'LOCKED', 'locked_at' => now()]);
        AdminLog::record('ACCOUNT', '관리자 계정 잠금', $account, $account->login_id, AdminLog::reason());

        return response()->json(['message' => '잠갔습니다.']);
    }

    public function unlock(AdminAccount $account)
    {
        $account->update(['status' => 'ACTIVE', 'locked_at' => null, 'failed_logins' => 0]);
        AdminLog::record('ACCOUNT', '관리자 계정 잠금 해제', $account, $account->login_id, AdminLog::reason());

        return response()->json(['message' => '잠금을 풀었습니다.']);
    }

    public function destroy(AdminAccount $account)
    {
        $this->notSelf($account);
        $this->guardLastSuper($account);
        AdminLog::record('ACCOUNT', '관리자 계정 삭제', $account, $account->login_id, AdminLog::reason());
        $account->delete();

        return response()->json(['message' => '삭제했습니다.']);
    }

    // ---- 내 계정 ----

    public function me(Request $request)
    {
        $admin = Auth::guard('admin')->user();
        $sessionId = $request->session()->getId();

        $logs = AdminLoginLog::query()->where('admin_account_id', $admin->id)->latest('id')->limit(30)->get();
        $devices = AdminLoginLog::query()->where('admin_account_id', $admin->id)->where('success', true)
            ->whereNull('logged_out_at')->whereNull('revoked_at')->latest('id')->limit(10)->get();

        return AdminPage::render('AdminDetail', [
            'section' => 'me',
            'title' => '내 계정',
            'sections' => [
                ['title' => '계정 정보', 'kv' => [
                    ['label' => '아이디', 'value' => $admin->login_id], ['label' => '이름', 'value' => $admin->admin_name],
                    ['label' => '이메일', 'value' => $admin->email], ['label' => '역할', 'value' => $admin->roleLabel()],
                    ['label' => '비밀번호 변경일', 'value' => AdminPage::date($admin->password_changed_at) ?? '변경 기록 없음'],
                ], 'actions' => [[
                    'label' => '비밀번호 변경', 'url' => '/admin/me/password',
                    'fields' => [
                        ['name' => 'current_password', 'label' => '현재 비밀번호', 'type' => 'password', 'required' => true],
                        ['name' => 'password', 'label' => '새 비밀번호', 'type' => 'password', 'required' => true, 'placeholder' => '8자 이상, 대문자와 특수문자 포함'],
                        ['name' => 'password_confirmation', 'label' => '새 비밀번호 확인', 'type' => 'password', 'required' => true],
                    ],
                ]]],
                ['title' => '접속 중인 기기', 'actions' => [['label' => '다른 기기 모두 로그아웃', 'url' => '/admin/me/logout-others', 'confirm' => '지금 쓰는 기기를 뺀 모든 기기에서 로그아웃합니다.']],
                    'columns' => [['key' => 'when', 'label' => '로그인 시각'], ['key' => 'ip', 'label' => 'IP'], ['key' => 'device', 'label' => '기기'], ['key' => 'current', 'label' => '구분']],
                    'rows' => $devices->map(fn ($log) => ['id' => $log->id, 'when' => AdminPage::date($log->created_at), 'ip' => $log->ip_address, 'device' => $log->device, 'current' => $log->session_id === $sessionId ? '현재 기기' : '다른 기기'])->all()],
                ['title' => '내 로그인 기록 (최근 30건)',
                    'columns' => [['key' => 'when', 'label' => '시각'], ['key' => 'result', 'label' => '결과'], ['key' => 'ip', 'label' => 'IP'], ['key' => 'device', 'label' => '기기']],
                    'rows' => $logs->map(fn ($log) => ['id' => $log->id, 'when' => AdminPage::date($log->created_at), 'result' => $log->success ? '성공' : '실패: '.$log->failure_reason, 'ip' => $log->ip_address, 'device' => $log->device])->all()],
            ],
        ]);
    }

    public function changeOwnPassword(Request $request)
    {
        $admin = Auth::guard('admin')->user();
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => [...BuyerInput::password(true)],
        ], self::PASSWORD_MESSAGES + ['current_password.required' => '현재 비밀번호를 입력해 주세요.']);

        if (! Hash::check($data['current_password'], $admin->password_hash)) {
            throw ValidationException::withMessages(['current_password' => '현재 비밀번호가 맞지 않습니다.']);
        }

        $admin->update(['password_hash' => $data['password'], 'password_changed_at' => now()]);
        AdminLoginLog::query()->where('admin_account_id', $admin->id)->where('session_id', '!=', $request->session()->getId())->whereNull('revoked_at')->update(['revoked_at' => now()]);
        AdminLog::record('ACCOUNT', '내 비밀번호 변경', $admin);

        return response()->json(['message' => '비밀번호를 바꿨습니다. 다른 기기는 로그아웃됩니다.']);
    }

    public function logoutOthers(Request $request)
    {
        $admin = Auth::guard('admin')->user();
        AdminLoginLog::query()->where('admin_account_id', $admin->id)->where('session_id', '!=', $request->session()->getId())->whereNull('revoked_at')->update(['revoked_at' => now()]);
        AdminLog::record('ACCOUNT', '다른 기기 로그아웃', $admin);

        return response()->json(['message' => '다른 기기를 로그아웃했습니다.']);
    }

    private function cleanPermissions(array $keys): array
    {
        return array_values(array_diff(array_unique($keys), ['accounts']));
    }

    private function notSelf(AdminAccount $account): void
    {
        if ($account->id === Auth::guard('admin')->id()) {
            throw ValidationException::withMessages(['account' => '내 계정은 이 작업을 할 수 없습니다.']);
        }
    }

    private function guardLastSuper(AdminAccount $account): void
    {
        if ($account->isSuper() && AdminAccount::query()->where('role', 'SUPER')->where('status', 'ACTIVE')->where('id', '!=', $account->id)->doesntExist()) {
            throw ValidationException::withMessages(['account' => '사용 중인 최고 관리자가 한 명뿐이라 이 작업을 할 수 없습니다.']);
        }
    }
}
