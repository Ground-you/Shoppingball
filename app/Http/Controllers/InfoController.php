<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class InfoController extends Controller
{
    public function show(string $page)
    {
        $pages = [
            'about' => [
                'title' => '회사소개',
                'body' => [
                    'ccuppang은 여러 판매자가 한 상점에서 상품을 올리는 쇼핑몰입니다.',
                    '구매자는 상품을 고르고 결제하고, 판매자는 주문을 확인하고 배송합니다.',
                ],
            ],
            'terms' => [
                'title' => '이용약관',
                'body' => [
                    '회원은 본인 정보로 가입하고, 주문과 결제는 로그인한 계정으로 진행합니다.',
                    '판매 중인 상품만 구매할 수 있으며, 재고가 없으면 결제가 완료되지 않습니다.',
                    '발송 전에는 취소를, 도착 후에는 환불이나 교환을 요청할 수 있습니다. 환불은 판매자가 상품을 확인한 뒤에 진행됩니다.',
                ],
            ],
            'privacy' => [
                'title' => '개인정보처리방침',
                'body' => [
                    '회원가입과 주문에 필요한 이름, 연락처, 주소, 결제 정보를 저장합니다.',
                    '비밀번호는 암호화해서 저장하고, 결제 비밀키는 서버에서만 사용합니다.',
                    '주문 내역 삭제는 구매자 화면에서만 숨기며, 판매자의 주문 기록은 남습니다.',
                ],
            ],
            'support' => [
                'title' => '고객센터',
                'body' => [
                    '주문 상태는 마이쇼핑의 주문 상세에서 확인합니다.',
                    '배송이 늦으면 주문 상세에 판매자가 남긴 지연 사유가 표시됩니다.',
                    '결제, 취소, 환불 문의는 주문번호와 함께 판매자 센터가 아니라 주문 상세의 상태를 먼저 확인해 주세요.',
                ],
            ],
        ];

        abort_unless(isset($pages[$page]), 404);

        // 관리자가 등록해 이미 시행 중인 약관이 있으면 그 내용을 보여 준다.
        $termType = ['terms' => 'TERMS', 'privacy' => 'PRIVACY'][$page] ?? null;
        $term = $termType ? DB::table('terms')->where('term_type', $termType)->where('effective_at', '<=', now())->orderByDesc('effective_at')->first() : null;
        if ($term) {
            $pages[$page] = ['title' => $term->title, 'body' => array_values(array_filter(preg_split('/\R+/', (string) $term->content)))];
        }
        $buyer = Auth::guard('buyer')->user();

        return view('app', [
            'page' => [
                'component' => 'Info',
                'shortcuts' => ['오늘도착', '신선마켓', '골드딜', '기획전', '해외직구', '브랜드특가'],
                'buyer' => $buyer ? [
                    'loginId' => $buyer->login_id,
                    'name' => $buyer->buyer_name,
                    'nickname' => $buyer->nickname,
                ] : null,
                'title' => $pages[$page]['title'],
                'body' => $pages[$page]['body'],
            ],
        ]);
    }
}
