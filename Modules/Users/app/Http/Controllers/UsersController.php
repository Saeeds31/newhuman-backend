<?php

namespace Modules\Users\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Modules\Users\Http\Requests\UserStoreRequest;
use Modules\Users\Http\Requests\UserUpdateRequest;
use Modules\Users\Models\Role;
use Modules\Users\Models\User;
use Modules\Wallet\Models\Wallet;

class UsersController extends Controller
{
    public function adminInfo(Request $request)
    {
        $user = $request->user();
        $permissions = $user->permissions;
        return response()->json([
            'message' => 'اطلاعات ادمین',
            'user' => $user,
            'permissions' => $permissions
        ]);
    }
    
    public function uploadAvatar(Request $request)
    {
        $user = $request->user();
        $request->validate([
            'avatar' => 'required|image|mimes:jpg,jpeg,png,webp|max:5120',
        ]);

        $file = $request->file('avatar');
        $webRoot = is_file(base_path('index.php')) ? base_path() : public_path(); $dir = $webRoot . '/storage_public/avatars';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        if (!empty($user->avatar) && str_starts_with(ltrim($user->avatar, '/'), 'storage_public/avatars/')) {
            $oldPath = $webRoot . '/' . ltrim($user->avatar, '/');
            if (is_file($oldPath)) {
                @unlink($oldPath);
            }
        }

        $ext = strtolower($file->getClientOriginalExtension() ?: 'jpg');
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            $ext = 'jpg';
        }
        $fileName = 'user_' . $user->id . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $file->move($dir, $fileName);

        $user->update([
            'avatar' => 'storage_public/avatars/' . $fileName,
        ]);
        $user->refresh();

        return response()->json([
            'message'    => 'تصویر پروفایل با موفقیت ذخیره شد.',
            'avatar'     => $user->avatar,
            'avatar_url' => $user->avatar_url,
            'user'       => $user,
        ]);
    }
    public function updateProfile(Request $request)
    {
        $user = $request->user();
        // اعتبارسنجی ورودی‌ها
        $validated = $request->validate([
            'full_name'     => 'nullable|string|max:255',
            'password'      => 'nullable|string|min:6',
            'national_code' => 'nullable|string|max:10|unique:users,national_code,' . $user->id,
            'birth_date'    => 'nullable|date',
        ]);

        // اگر پسورد فرستاده شده بود، هش کنیم
        if (!empty($validated['password'])) {
            $validated['password'] = bcrypt($validated['password']);
        } else {
            unset($validated['password']); // اگر نبود، حذفش کنیم تا مقدار قبلی تغییر نکنه
        }

        // آپلود فایل آواتار یا ذخیره مقدار ارسالی
        if ($request->hasFile('avatar')) {
            $file = $request->file('avatar');
            $webRoot = is_file(base_path('index.php')) ? base_path() : public_path(); $dir = $webRoot . '/storage_public/avatars';
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $ext = strtolower($file->getClientOriginalExtension() ?: 'jpg');
            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                $ext = 'jpg';
            }
            $fileName = 'user_' . $user->id . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            $file->move($dir, $fileName);
            $validated['avatar'] = 'storage_public/avatars/' . $fileName;
        } elseif ($request->filled('avatar')) {
            $validated['avatar'] = $request->input('avatar');
        }

        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'avatar')) {
            $user->update($validated);
        } elseif (!empty($validated)) {
            $safeFields = array_diff_key($validated, ['avatar' => true]);
            if (!empty($safeFields)) {
                $user->update($safeFields);
            }
        }

        return response()->json([
            'message' => 'پروفایل با موفقیت بروزرسانی شد.',
            'user'    => $user
        ]);
    }

    // لیست کاربران
    public function userProfile(Request $request)
    {
        $user = $request->user();
        return response()->json([
            'user' => $user,
            'message' => 'اطلاعات کاربر'
        ]);
    }
    public function index(Request $request)
    {
        $query = User::with(['roles', 'wallet'])
            ->whereHas('roles', function ($q) {
                $q->where('slug', 'customer');
            });

        if ($search = $request->get('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('full_name', 'like', "%{$search}%")
                    ->orWhere('mobile', 'like', "%{$search}%");
            });
        }

        $users = $query->paginate(20);

        return response()->json($users);
    }
    // لیست مدیران
    public function managerIndex(Request $request)
    {
        $query = User::with(['roles',  'wallet']);
        if ($search = $request->get('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('full_name', 'like', "%{$search}%")
                    ->orWhere('mobile', 'like', "%{$search}%");
            });
        }
        $users = $query->whereHas('roles', function ($query) {
            $query->whereNotIn('slug', ['customer', 'superAdmin']);
        })->get();
        return response()->json($users);
    }
    // ساخت کاربر جدید
    public function store(UserStoreRequest $request)
    {
        $data = $request->validated();
        $customerRoleId = Role::where('slug', 'customer')->value('id');
        if (!$customerRoleId) {
            return response()->json([
                'message' => 'نقش پیشفرض مشتری وجود ندارد لطفا این نقش را در دیتابیس تعریف کنید'
            ], 422);
        }
        $data['password'] = Hash::make($data['password']);
        $user = User::create($data);
        Wallet::create([
            'user_id' => $user->id,
            'balance' =>  0,
        ]);
        $user->roles()->sync([$customerRoleId]);
        return response()->json($user->load(['roles', 'wallet']), 201);
    }

    // نمایش یک کاربر
    public function show(User $user)
    {
        return response()->json($user->load(['roles',  'wallet']));
    }

    // ویرایش کاربر
    public function update(UserUpdateRequest $request, User $user)
    {
        $data = $request->validated();
        if (isset($data['mobile'])) {
            unset($data['mobile']);
        }
        if (!empty($data['password'])) {
            $data['password'] = Hash::make($data['password']);
        } else {
            unset($data['password']);
        }
        $user->update($data);
        return response()->json($user->load(['roles',  'wallet']));
    }

    // حذف کاربر
    public function destroy(User $user)
    {
        $user->delete();
        return response()->json(['message' => 'User deleted successfully']);
    }
}

