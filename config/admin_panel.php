<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Admin panel access
    |--------------------------------------------------------------------------
    |
    | Who may use the Blade administration panel.
    |
    | This cannot be decided from `users.role`: that column is an enum of
    | coaching types - head_coach, assistant_coach, qb, performance_coach -
    | with NOT NULL DEFAULT 'head_coach'. It has no value meaning
    | "administrator", so every row in the table, including the real admin
    | account, reads as head_coach. Nor can it be decided from permissions:
    | UserTypeRolesSeeder grants head_coach every permission that exists, so
    | a `permission:` check waves a coach straight through.
    |
    | So access is an explicit allow list, and the default reproduces the
    | access that already exists: LoginController::attemptLogin() refuses
    | every address except this one, so this one account is, today, the only
    | thing that can hold an admin web session by logging in.
    |
    | Anyone holding the platform-level `super_admin` Spatie role is also
    | allowed - that role exists precisely to name a platform administrator.
    |
    | Comma-separated. Keep it short, and prefer granting super_admin.
    |
    */

    'emails' => env('ADMIN_PANEL_EMAILS', 'human@admin.com'),

];
