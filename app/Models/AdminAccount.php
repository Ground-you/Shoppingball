<?php

namespace App\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;

class AdminAccount extends Authenticatable
{
    use SoftDeletes;

    /** 메뉴 권한 키 => 화면에 보이는 이름 */
    public const PERMISSIONS = [
        'sellers' => '판매자·입점',
        'community' => '구매자·리뷰·문의·신고',
        'catalog' => '상품·재고',
        'orders' => '주문·배송·클레임·결제',
        'money' => '정산·쿠폰',
        'content' => '배너·이벤트·콘텐츠',
        'stats' => '통계',
        'settings' => '쇼핑몰·정책 설정',
        'accounts' => '관리자 계정·활동 기록',
    ];

    public const MAX_FAILED_LOGINS = 5;

    protected $table = 'admin_accounts';

    protected $fillable = [
        'login_id',
        'password_hash',
        'admin_name',
        'email',
        'role',
        'permissions',
        'status',
        'failed_logins',
        'locked_at',
        'last_login_at',
        'password_changed_at',
    ];

    protected $hidden = ['password_hash'];

    protected function casts(): array
    {
        return [
            'password_hash' => 'hashed',
            'permissions' => 'array',
            'locked_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password_changed_at' => 'datetime',
        ];
    }

    public function getAuthPassword(): string
    {
        return $this->password_hash;
    }

    public function isSuper(): bool
    {
        return $this->role === 'SUPER';
    }

    /** 이 관리자가 쓸 수 있는 메뉴 키 목록 */
    public function allowed(): array
    {
        return $this->isSuper() ? array_keys(self::PERMISSIONS) : array_values(array_intersect((array) $this->permissions, array_keys(self::PERMISSIONS)));
    }

    public function canUse(string $key): bool
    {
        return in_array($key, $this->allowed(), true);
    }

    public function roleLabel(): string
    {
        return $this->isSuper() ? '최고 관리자' : '일반 관리자';
    }
}
