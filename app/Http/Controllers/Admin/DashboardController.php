<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\AdminPage;

class DashboardController extends Controller
{
    public function index()
    {
        return AdminPage::render('AdminDashboard', [
            'section' => 'dashboard',
            'title' => '대시보드',
            'subtitle' => '관리자 기능을 단계별로 추가하고 있습니다. 왼쪽 메뉴에서 사용할 수 있는 기능을 확인하세요.',
            'cards' => [],
        ]);
    }
}
