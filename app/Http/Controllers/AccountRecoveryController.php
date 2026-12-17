<?php

namespace App\Http\Controllers;

use App\Models\Buyer;
use App\Support\BuyerInput;
use App\Support\VerificationCode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;

class AccountRecoveryController extends Controller
{
    public function show(string $mode)
    {
        abort_unless(in_array($mode, ['find', 'reset'], true), 404);

        return view('app', [
            'page' => [
                'component' => 'AccountRecovery',
                'mode' => $mode,
                'shortcuts' => ['오늘도착', '신선마켓', '골드딜', '기획전', '해외직구', '브랜드특가'],
                'buyer' => null,
            ],
        ]);
    }

    public function find(Request $request)
    {
        $data = $request->validate([
            'buyer_name' => ['required', 'string', 'max:50'],
            'email' => ['required', 'email:rfc', 'max:100'],
        ], [
            'buyer_name.required' => '이름을 입력해 주세요.',
            'email.required' => '이메일을 입력해 주세요.',
        ]);

        $buyer = Buyer::query()
            ->where('email', $data['email'])
            ->where('buyer_name', $data['buyer_name'])
            ->where('status', 'ACTIVE')
            ->first();

        if ($buyer) {
            Mail::raw("가입하신 아이디는 {$buyer->login_id} 입니다.", function ($message) use ($buyer) {
                $message->to($buyer->email)->subject('ccuppang 아이디 안내');
            });
        }

        return response()->json(['message' => '이름과 이메일이 맞으면 아이디를 메일로 보냈습니다.']);
    }

    public function sendReset(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:100'],
        ], [
            'email.required' => '이메일을 입력해 주세요.',
        ]);

        $buyer = Buyer::query()->where('email', $data['email'])->where('status', 'ACTIVE')->first();

        if ($buyer) {
            VerificationCode::send($buyer->email, 'buyer-reset', 'ccuppang 비밀번호 재설정', '비밀번호를 다시 정하려면 아래 번호를 입력해 주세요.');
        }

        return response()->json(['message' => '가입된 이메일이면 인증번호를 보냈습니다.']);
    }

    public function reset(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:100'],
            'code' => ['required', 'digits:6'],
            'password' => BuyerInput::password(),
        ], [
            ...BuyerInput::messages(),
            'code.required' => '인증번호를 입력해 주세요.',
            'code.digits' => '인증번호는 숫자 6자리입니다.',
        ]);

        $buyer = Buyer::query()->where('email', $data['email'])->where('status', 'ACTIVE')->first();

        if (! $buyer) {
            return response()->json(['message' => '계정을 찾을 수 없습니다.'], 422);
        }

        VerificationCode::check($buyer->email, 'buyer-reset', $data['code']);
        $buyer->forceFill(['password_hash' => $data['password']])->save();

        return response()->json(['message' => '비밀번호를 바꿨습니다. 로그인해 주세요.', 'redirect' => route('login')]);
    }

    public function sendEmailCode()
    {
        /** @var Buyer $buyer */
        $buyer = Auth::guard('buyer')->user();
        VerificationCode::send($buyer->email, 'buyer-email', 'ccuppang 이메일 인증', '이메일이 본인 것인지 확인하는 번호입니다.');

        return response()->json(['message' => '인증번호를 메일로 보냈습니다.']);
    }

    public function confirmEmail(Request $request)
    {
        $data = $request->validate(['code' => ['required', 'digits:6']], [
            'code.required' => '인증번호를 입력해 주세요.',
            'code.digits' => '인증번호는 숫자 6자리입니다.',
        ]);

        /** @var Buyer $buyer */
        $buyer = Auth::guard('buyer')->user();
        VerificationCode::check($buyer->email, 'buyer-email', $data['code']);
        $buyer->forceFill(['email_verified_at' => now()])->save();

        return response()->json(['message' => '이메일을 확인했습니다.']);
    }

    public function sendPhoneCode()
    {
        /** @var Buyer $buyer */
        $buyer = Auth::guard('buyer')->user();

        if (! $buyer->phone) {
            return response()->json(['message' => '휴대폰 번호를 먼저 저장해 주세요.'], 422);
        }

        VerificationCode::send($buyer->email, 'buyer-phone', 'ccuppang 휴대폰 인증', '휴대폰 번호 '.$buyer->phone.' 확인 번호입니다. 문자 대신 가입 메일로 보냅니다.');

        return response()->json(['message' => '인증번호를 가입 메일로 보냈습니다.']);
    }

    public function confirmPhone(Request $request)
    {
        $data = $request->validate(['code' => ['required', 'digits:6']], [
            'code.required' => '인증번호를 입력해 주세요.',
            'code.digits' => '인증번호는 숫자 6자리입니다.',
        ]);

        /** @var Buyer $buyer */
        $buyer = Auth::guard('buyer')->user();
        VerificationCode::check($buyer->email, 'buyer-phone', $data['code']);
        $buyer->forceFill(['phone_verified_at' => now()])->save();

        return response()->json(['message' => '휴대폰 번호를 확인했습니다.']);
    }
}
