<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** 관리자가 올린 공지, FAQ, 이벤트를 구매자에게 보여 준다. (Info 화면을 그대로 쓴다) */
class PublicContentController extends Controller
{
    public function notices()
    {
        $lines = DB::table('notices')->whereNull('deleted_at')->where('is_public', true)->orderByDesc('published_at')->limit(50)->get()
            ->flatMap(fn ($n) => ['■ '.$n->title.' ('.date('Y-m-d', strtotime((string) $n->published_at)).')', $n->content])->all();

        return $this->render('공지사항', $lines ?: ['등록된 공지가 없습니다.']);
    }

    public function faq()
    {
        $lines = DB::table('faqs')->whereNull('deleted_at')->where('is_public', true)->orderBy('display_order')->orderBy('id')->get()
            ->flatMap(fn ($f) => ['Q. '.$f->question, 'A. '.$f->answer])->all();

        return $this->render('자주 묻는 질문', $lines ?: ['등록된 질문이 없습니다.']);
    }

    public function events()
    {
        $now = now();
        $lines = DB::table('events')->where('is_public', true)->whereNull('ended_at')
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $now))
            ->orderByDesc('id')->get()
            ->flatMap(fn ($e) => array_values(array_filter([
                '■ '.($e->kind === 'EXHIBITION' ? '[기획전] ' : '[이벤트] ').$e->title,
                $e->summary,
                $e->ends_at ? '기간: ~ '.date('Y-m-d H:i', strtotime((string) $e->ends_at)) : null,
                $e->content,
            ])))->all();

        return $this->render('진행 중인 이벤트·기획전', $lines ?: ['진행 중인 이벤트가 없습니다.']);
    }

    private function render(string $title, array $body)
    {
        $buyer = Auth::guard('buyer')->user();

        return view('app', ['page' => [
            'component' => 'Info',
            'shortcuts' => ['오늘도착', '신선마켓', '골드딜', '기획전', '해외직구', '브랜드특가'],
            'buyer' => $buyer ? ['loginId' => $buyer->login_id, 'name' => $buyer->buyer_name, 'nickname' => $buyer->nickname] : null,
            'title' => $title,
            'body' => $body,
        ]]);
    }
}
