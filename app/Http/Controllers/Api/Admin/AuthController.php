<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Audit;
use App\Support\Normalizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $r)
    {
        $r->validate(['login' => 'required|string', 'password' => 'required|string']);
        $login = $r->login;
        $user = User::where('type', User::TYPE_STAFF)
            ->where(fn ($q) => $q->where('email', strtolower($login))->orWhere('phone', Normalizer::phone($login) ?? '-'))
            ->first();
        if (! $user || ! Hash::check($r->password, $user->password) || ! $user->is_active) {
            throw ValidationException::withMessages(['login' => 'Login details are not correct.']);
        }
        $user->update(['last_login_at' => now()]);
        auth()->setUser($user);
        Audit::log('staff.login', $user);

        return [
            'token' => $user->createToken('admin-portal', ['staff'])->plainTextToken,
            ...$this->profile($user),
        ];
    }

    public function me(Request $r)
    {
        return $this->profile($r->user());
    }

    public function logout(Request $r)
    {
        $r->user()->currentAccessToken()?->delete();

        return ['message' => 'Logged out'];
    }

    private function profile(User $u): array
    {
        $u->load('scopes.lga:id,name', 'scopes.centre:id,name');

        return [
            'user' => $u->only(['id', 'name', 'phone', 'email']),
            'roles' => $u->getRoleNames(),
            'modules' => \App\Support\Modules::settings(),
            'scopes' => [
                'lgas' => $u->scopes->whereNotNull('lga_id')->map(fn ($s) => ['id' => $s->lga_id, 'name' => $s->lga?->name])->values(),
                'centres' => $u->scopes->whereNotNull('verification_centre_id')->map(fn ($s) => ['id' => $s->verification_centre_id, 'name' => $s->centre?->name])->values(),
            ],
        ];
    }
}
