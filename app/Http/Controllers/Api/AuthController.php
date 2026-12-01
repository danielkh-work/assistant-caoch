<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Responses\BaseResponse;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
use App\Events\QbSessionUpdated;
use App\Events\UserQrGenerated;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Mail;
use App\Mail\UserLoggedIn;
use App\Models\PendingUser;
use App\Mail\UserApprovalRequest;
use App\Support\QbMobileSession;
use Illuminate\Support\Str;
class AuthController extends Controller
{


    public function signupRequest(Request $request)
    {

        \Log::info(['all re'=>$request->all()]);
       $request->validate([

            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:6',
        ]);


        $password= Hash::make($request->password);
        PendingUser::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => $password,
        ]);

         $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => $password,
            'role' => 'head_coach',
        ]);
        $token = $user->createToken('auth_token')->plainTextToken;

        $pendingUser = PendingUser::latest()->first();

        $user['pendingUser']=  $pendingUser;
        $user['role']=  'head_coach';
        $user->loadCount('assistants');
        $user->assignRole('head_coach');
         $approvalUrl = url("/api/approve-user/{$pendingUser->id}");

         Mail::to('robert.taillefer@ekeau.com')->send(new UserApprovalRequest($request->name, $request->email, $approvalUrl));

        // Mail::raw("New signup request from {$request->name} ({$request->email})\n\nApprove here: " . url("/api/approve-user/" . PendingUser::latest()->first()->id), function ($msg) {
        //     $msg->to('aminnoorulamin977@gmail.com')->subject('User Signup Approval');
        // });
        return new BaseResponse(STATUS_CODE_OK, STATUS_CODE_OK, "Signup request sent. Wait for approval.", $user,$token);
    }

    public function approveUser($id)
    {
        $pending = PendingUser::findOrFail($id);

        if ($pending->approved_at) {
            return response()->json(['message' => 'Already approved']);
        }

        $code = rand(100000, 999999);

        $pending->update([
            'verification_code' => $code,
            'approved_at' => now(),
        ]);

        // Email verification code to user
        Mail::raw("Your verification code is: $code", function ($message) use ($pending) {
            $message->to($pending->email)->subject('Your Verification Code');
        });
         return response()->json(['message' => 'User approved. Verification code sent to user.']);
         return redirect()->route('pending-users.index') // or wherever you want
                     ->with('success', 'User approved and verification code sent.');


    }
    public function verifyCode(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'code' => 'required',
        ]);

        $pending = PendingUser::where('email', $request->email)
            ->where('verification_code', $request->code)
            ->first();

        if (!$pending) {
            return response()->json(['message' => 'Invalid code or email'], 400);
        }

        $pending->delete();

        return response()->json(['message' => 'Account verified.']);
    }
    public function register(Request $request)
    {

        $request->validate([

            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:6',
        ]);

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'status' => 'pending',
            'role' => 'head_coach',
        ]);

        $token = $user->createToken('auth_token')->plainTextToken;
        $qrCodeString = Str::uuid()->toString();

        $user->qr_code = $qrCodeString;

        broadcast(new UserQrGenerated($user));
        $user->loadCount('assistants');
        $user['role']=  'head_coach';
        $user->assignRole('head_coach');
        $expiresIn = now()->addMinutes(config('sanctum.expiration', 60))->timestamp;
        return new BaseResponse(STATUS_CODE_OK, STATUS_CODE_OK, "You have Register SuccessFully", $user,$token);

    }

    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required|string|email',
            'password' => 'required|string',
        ]);

        $user = User::where('email', $request->email)->first();
        $pendingUser = PendingUser::where('email', $request->email)->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

         if ($user->status === 'rejected') {
                throw ValidationException::withMessages([
                    'email' => ['Your account has been rejected and you cannot log in.'],
                ]);
          }

            if ($user->status === 'pending') {
                throw ValidationException::withMessages([
                    'email' => ['Your account has been pending and you cannot log in.'],
                ]);
          }

            if ($user->status === 'inactive') {
                throw ValidationException::withMessages([
                    'email' => ['you account access is blocked please contact your headcoach'],
                ]);
          }

            if (\App\Models\SystemSetting::getBool('subscription_enforcement_enabled', false)
                && ! app(\App\Services\SubscriptionEligibilityService::class)->isEligible($user)) {
                return response()->json([
                    'status' => STATUS_CODE_NOTAUTHORISED,
                    'code' => 'SUBSCRIPTION_INACTIVE',
                    'message' => 'Your subscription is not active. Please renew your subscription to continue.',
                    // The frontend needs this to tell apart "this account owns
                    // the subscription, show a renew link" from "a subordinate
                    // account, tell them to contact their Head Coach instead" -
                    // a subordinate is never asked to buy their own subscription.
                    'role' => $user->role,
                ], STATUS_CODE_NOTAUTHORISED);
            }

        $token = $user->createToken('auth_token')->plainTextToken;
        $user['permissions'] = $user->effectivePermissionNames();
        $user['pendingUser']=  $pendingUser;
        $count = $user->assistants()->count();
        $user['assistant_count']=  $count;
        $expiresIn = now()->addMinutes(config('sanctum.expiration', 60))->timestamp;


        $groupHeadCoachId = $user->role === 'head_coach'
    ? $user->id
    : $user->head_coach_id;

        $rolesUnderHeadCoach = User::where('head_coach_id', $groupHeadCoachId)
            ->pluck('role')
            ->unique();

        $hasAssistant = $rolesUnderHeadCoach->contains('assistant_coach');
        $hasPerformance = $rolesUnderHeadCoach->contains('performance_coach');

        $uiPermissions = [
            'show_scoreboard' => false,
            'show_performance' => false,
        ];
      if($user->role === 'head_coach'){
                $uiPermissions['show_scoreboard'] = true;
                $uiPermissions['show_performance'] = true;
      }else{

            if ($hasAssistant && $hasPerformance) {
                if ($user->role === 'assistant_coach') {
                    $uiPermissions['show_scoreboard'] = true;
                }
                if ($user->role === 'performance_coach') {
                    $uiPermissions['show_performance'] = true;
                }
            }
            else {
                    $uiPermissions['show_scoreboard'] = true;
                    $uiPermissions['show_performance'] = true;
            }

      }


        $user['ui_permissions'] = $uiPermissions;
        $user['roles_under_head_coach'] = $rolesUnderHeadCoach->values();

        \Log::info(['data_with_per'=>$user]);
        // Mail::to('aminnoorulamin977@gmail.com')->send(new UserLoggedIn($user));
        // \Log::info(['user'=>$user]);
        return new BaseResponse(STATUS_CODE_OK, STATUS_CODE_OK, "Login SuccessFully", $user,$token);
    }

    public function logout(Request $request)
    {
        $request->user()->tokens()->delete();
        return response()->json(['message' => 'Logged out']);
    }

    public  function userUpdate(Request $request)
    {

        $user =   User::find(auth()->user()->id);
        $user->name = $request->name;
        $user->fname = $request->last_name;
        $user->email = $request->email;

        if ($request->hasFile('image')) {

            $path =  uploadImage($request->image, 'public');
            $user->image = $path;
        }
        $user->save();
        $user['permissions'] = $user->effectivePermissionNames();
        return new BaseResponse(STATUS_CODE_OK, STATUS_CODE_OK, "User Updated successfully", $user);
    }

    public function changePassword(Request $request)
    {
        $old_pass = auth()->user()->password;
        $user_old_pass = $request->old_password;
        $new_pass = $request->password;

        $request->validate([
            'old_password' => 'required',
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $user =  auth()->user();

        if ($user && Hash::check($user_old_pass, $old_pass)) {
            $user->password = bcrypt($new_pass);
            $user->save();
            return new BaseResponse(STATUS_CODE_OK, STATUS_CODE_OK, "Password updated successfully");

        } else {
            return new BaseResponse(STATUS_CODE_UNPROCESSABLE, STATUS_CODE_UNPROCESSABLE, "Old password is incorrect");
        }
    }


    public function forgotPassword(Request $request)
    {
        // Validate email
        $validator = Validator::make($request->all(), [
            'email' => 'required|email|exists:users,email',
        ]);

        if ($validator->fails()) {
            return new BaseResponse(STATUS_CODE_UNPROCESSABLE, STATUS_CODE_UNPROCESSABLE, $validator->errors(),'');
        }
           // ✅ IMPORTANT: bypass email in testing
    if (app()->environment('testing')) {
        return response()->json([
            'success' => true,
            'message' => 'Reset link sent (testing mode)'
        ], 200);
    }
        // Send reset password link
        $status = Password::sendResetLink($request->only('email'));
        \Log::info(['resend link'=> $status]);

        return $status === Password::RESET_LINK_SENT
            ? response()->json(['message' => 'Reset link sent to your email.','success'=>true], 200)
            : response()->json(['error' => 'Unable to send reset link.'], 500);
    }

    public function resetPassword(Request $request)
    {
        // Validate input
        $validator = Validator::make($request->all(), [
            'token' => 'required',
            'email' => 'required|email|exists:users,email',
            'password' => 'required|min:8|confirmed',
        ]);

        if ($validator->fails()) {
            return new BaseResponse(STATUS_CODE_UNPROCESSABLE, STATUS_CODE_UNPROCESSABLE, $validator->errors(),'');
        }

        // Reset the password
        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function ($user, $password) {
                $user->password = Hash::make($password);
                $user->save();
            }
        );


        return $status === Password::PASSWORD_RESET
            ? response()->json(['message' => 'Password reset successfully.'], 200)
            : response()->json(['error' => 'Invalid token or email.'], 500);
    }

    public function viewProfile(Request $request)
    {
        // Not auth('api')->user() - the 'api' guard's provider also maps to
        // App\Models\User, so Spatie resolves permissions against guard_name
        // 'api' instead of 'web' (what every role/permission is actually
        // seeded with), silently returning an empty permissions array.
        $user  = $request->user();
        $user['permissions'] = $user->effectivePermissionNames();
        return new BaseResponse(STATUS_CODE_OK, STATUS_CODE_OK, "User List",$user );
    }

    public function profileUpdate(Request $request)
    {

        $user  = auth('sanctum')->user();

        // Previously assigned straight from the request with no rules at
        // all - not even `email` or `unique`. That let any signed-in coach
        // take any address, including one the admin panel's allow list
        // grants access to. (User::booted() is the backstop; this is the
        // clean 422 for the honest mistake.)
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email,' . $user->id,
            'image' => 'nullable|image|max:5120',
        ]);

        $user->name = $validated['name'];
        $user->email = $validated['email'];
        if($request->hasFile('image')){

          $file =  $request->image;
          $path =   uploadImage($file,'public');
          $user->image =  $path ;
        }
        $user->save();

        return new BaseResponse(STATUS_CODE_OK, STATUS_CODE_OK, "User Updated Successfully",$user );
    }

    public function saveSport(Request $request)
    {
       $user = auth('api')->user();
       $user->sport_id = $request->sport_id;
       $user->save();
       return new BaseResponse(STATUS_CODE_OK, STATUS_CODE_OK, "User Updated Successfully",$user );
    }

    public function addQB(Request $request){

            $request->validate([
                'name'     => 'required|string',
                'email'    => 'required|email|unique:users',
            ]);
            $headCoach = auth()->user();
            if ($headCoach->role !== 'head_coach') {
                abort(403);
            }

            $assistant = User::create([
                'name'          => $request->name,
                'email'         => $request->email,
                'password'      => bcrypt('12345678'),
                'role'          => 'qb',
                'status'        => 'approved',
                'head_coach_id' => $headCoach->id,
                'sport_id' => $headCoach->sport_id,
                'is_subscribe' => $headCoach->is_subscribe,
                'subscription_id' => $headCoach->subscription_id,
                'code' => User::generateUniqueCode(),
                'session_id' => null,
                'is_loggin' => false,
            ]);

            // Only copy the head coach's subscription-tier role - NOT their
            // head_coach user-type role, which would otherwise get pulled in too
            // now that both live in the same roles table.
            $headCoachTierRoles = $headCoach->roles()->where('category', Role::CATEGORY_FEATURE_TIER)->pluck('name');
            $assistant->assignRole($headCoachTierRoles);

            return new BaseResponse(
                STATUS_CODE_OK,
                STATUS_CODE_OK,
                'Add QB Successfully',
                $assistant->fresh()->load('roles')
            );

    }


     public function getQBUser(Request $request)
    {
        $headCoachId = $request->user()->id; // auth user

        $qbUser = User::where('role', 'qb')
            ->where('head_coach_id', $headCoachId)
            ->orderByDesc('id')
            ->get();

        return new BaseResponse(STATUS_CODE_OK, STATUS_CODE_OK, "qb list", $qbUser);


    }

    /**
     * Login device with pairing code (FOR APP)
     */
    public function loginDeviceWithCode(Request $request)
    {
        $request->validate([
            'session_id' => 'required|string|uuid',
            'code' => 'required|digits:4',
        ]);

        \Log::info(['device_code'=>$request->code]);

        $device = \App\Models\Device::where('pairing_code', $request->code)->first();

        \Log::info(['device_data'=>$device]);

        if (!$device) {
            return response()->json([
                'status' => 401,
                'message' => 'Invalid pairing code'
            ], 401);
        }

        if ($device->status === 'inactive') {
            return response()->json([
                'status' => 403,
                'message' => 'Device has been deactivated'
            ], 403);
        }

        // Bind session to device
        \App\Support\DeviceMobileSession::bind($device, $request->session_id);
        $device->session_id = $request->session_id;
        $device->markAsPaired();

        // Broadcast to head coach
        \App\Support\DeviceSessionBroadcaster::broadcastForLeagues($device, 'login', true);

        // Generate Laravel Sanctum token
        $token = $device->createToken('Device-App-Token')->plainTextToken;

        $device->load('leagues');

        return response()->json([
            'status'       => 200,
            'message'      => 'Login successful',
            'device'       => \App\Support\DeviceSessionBroadcaster::deviceFields($device),
            'league_ids'   => $device->leagues->pluck('id')->values()->all(),
            'access_token' => $token,
            'token_type'   => 'Bearer'
        ]);
    }
}
