<?php

namespace App\Http\Controllers\Seller;

use App\Http\Controllers\Controller;
use App\Models\SellerMember;
use App\Support\BuyerInput;
use App\Support\SellerContext;
use App\Support\SellerPage;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StaffController extends Controller
{
    public function index()
    {
        $this->owner();
        $seller = SellerContext::seller();

        return SellerPage::render('SellerStaff', [
            'section' => 'staff',
            'members' => SellerMember::query()
                ->where('seller_id', $seller->id)
                ->orderBy('id')
                ->get()
                ->map(fn (SellerMember $member) => [
                    'id' => $member->id,
                    'name' => $member->member_name,
                    'email' => $member->login_email,
                    'role' => $member->member_role === 'OWNER' ? '대표' : '직원',
                    'owner' => $member->member_role === 'OWNER',
                    'active' => $member->status === 'ACTIVE',
                ]),
        ]);
    }

    public function store(Request $request)
    {
        $seller = $this->owner();
        $data = $request->validate([
            'member_name' => ['required', 'string', 'min:2', 'max:50'],
            'login_email' => ['required', 'email:rfc', 'max:100', Rule::unique('seller_members', 'login_email')],
            'password' => BuyerInput::password(),
        ], [
            ...BuyerInput::messages(),
            'member_name.required' => '직원 이름을 입력해 주세요.',
            'login_email.required' => '이메일을 입력해 주세요.',
            'login_email.unique' => '이미 사용 중인 이메일입니다.',
        ]);

        SellerMember::query()->create([
            'seller_id' => $seller->id,
            'login_email' => $data['login_email'],
            'password_hash' => $data['password'],
            'member_name' => $data['member_name'],
            'member_role' => 'STAFF',
            'status' => 'ACTIVE',
        ]);

        return response()->json(['redirect' => route('seller.staff.index')]);
    }

    public function update(Request $request, SellerMember $member)
    {
        $seller = $this->owner();
        abort_unless($member->seller_id === $seller->id && $member->member_role !== 'OWNER', 404);

        $data = $request->validate([
            'status' => ['required', Rule::in(['ACTIVE', 'LOCKED'])],
        ]);

        $member->forceFill(['status' => $data['status']])->save();

        return response()->json(['redirect' => route('seller.staff.index')]);
    }

    private function owner()
    {
        $member = SellerContext::member();
        abort_unless($member->member_role === 'OWNER', 403);

        return SellerContext::seller();
    }
}
