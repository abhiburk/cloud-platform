<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Filament\Support\CloudBillLinks;
use App\Models\Staff;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Modules\Billing\Application\StaffAccess;

/**
 * GET /admin/cloudbill?to=customers/{id} (behind the admin sign-in): opens that CloudBill page signed in as the same
 * staff member when CloudBill knows them (one-time link, CloudBill ADR-0063), else the plain page.
 */
final class OpenCloudBillController
{
    public function __invoke(Request $request, StaffAccess $access): RedirectResponse
    {
        $to = $request->string('to')->toString();
        $path = preg_match('#^[A-Za-z0-9/_-]{0,300}(\?tableSearch=[A-Za-z0-9._-]{1,120})?$#D', $to) === 1 && ! str_contains($to, '//') ? trim($to, '/') : '';
        $staff = $request->user('staff');
        $link = $staff instanceof Staff ? $access->signInLink($staff->email, $path) : null;

        return redirect()->away($link ?? CloudBillLinks::direct($path));
    }
}
