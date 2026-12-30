<?php

namespace App\Http\Controllers;

use App\Services\AccountDeletionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AccountController extends Controller
{
    /** 退会（本人だけ） */
    public function destroy(Request $request, AccountDeletionService $service)
    {
        $validated = $request->validate([
            'password' => ['required', 'string', 'current_password:web'],
            'keep_blogs' => ['required', 'boolean'],
        ], [
            'password.current_password' => 'パスワードが違います。',
        ]);

        $user = $request->user();

        abort_if($service->isLastAdmin($user), 422, '管理者が1人だけのため、退会できません。');

        $service->delete($user, $request->boolean('keep_blogs'));

        // logout() は削除したユーザーを保存し直してしまうため、使わない
        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }
}
