<?php

namespace App\Modules\Kol\Experience\Controllers;

use App\Modules\Kol\Application\Email\WelcomeMailCenter;
use App\Modules\Kol\Application\Email\WelcomeTemplate;
use App\Modules\Kol\Application\Email\WooEmailInventory;
use App\Modules\Logistics\Application\Email\ShippingEmailCenter;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;

final class KolEmailCenterController
{
    public function index(Request $request, WelcomeMailCenter $center, WooEmailInventory $inventory, ShippingEmailCenter $shippingCenter)
    {
        $admin = $request->user()->can('system.permissions.manage');
        $affiliateAllowed = $admin && $request->user()->can('kol.view') && $request->user()->can('kol.affiliates.manage');
        $woo = $inventory->read();
        $shipping = $admin ? ['settings' => $shippingCenter->settings($request->user()), 'records' => $shippingCenter->records()] : null;
        if (! $affiliateAllowed) {
            return Inertia::render('Marketing/EmailCenter/Index', ['woo' => $woo, 'shipping' => $shipping, 'affiliate' => null, 'canManageWoo' => $admin, 'wooWriteEnabled' => $admin && (bool) config('kol.woo_email_management.enabled', false)]);
        }
        $search = trim((string) $request->input('search', ''));
        $size = (int) $request->input('per_page', 50);
        if (! in_array($size, [20, 50, 100], true)) {
            $size = 50;
        }
        $tasks = DB::table('kol_email_tasks')->where('type', WelcomeMailCenter::TYPE);
        if ($search !== '') {
            $tasks->where(fn ($q) => $q->where('recipient', 'like', '%'.$search.'%')->orWhere('coupon_code', 'like', '%'.$search.'%')->orWhere('id', 'like', '%'.$search.'%'));
        }
        $tasks = $tasks->orderByDesc('created_at')->paginate($size, ['id', 'kol_id', 'recipient', 'affiliate_id', 'coupon_code', 'status', 'result_code', 'due_at', 'sent_at', 'created_at'])->withQueryString();
        $labels = ['pending' => '待发送', 'preparing' => '准备中', 'sending' => '发送中', 'sent' => '已提交 SMTP', 'needs_review' => '待核查', 'cancelled' => '已取消'];
        $tasks->through(function ($task) use ($labels) {
            $task->status_label = $labels[$task->status] ?? $task->status;
            foreach (['due_at', 'sent_at', 'created_at'] as $f) {
                if ($task->$f) {
                    $task->$f = Carbon::parse($task->$f, config('app.timezone'))->timezone('Asia/Shanghai')->format('Y-m-d H:i:s');
                }
            }

            return $task;
        });

        return Inertia::render('Marketing/EmailCenter/Index', ['woo' => $woo, 'shipping' => $shipping, 'canManageWoo' => $admin, 'wooWriteEnabled' => $admin && (bool) config('kol.woo_email_management.enabled', false), 'affiliate' => [
            'settings' => $center->settings(), 'tasks' => $tasks, 'search' => $search, 'active' => WelcomeMailCenter::active(), 'variables' => [...WelcomeTemplate::REQUIRED, 'name'],
        ]]);
    }

    public function update(Request $request, WelcomeMailCenter $center)
    {
        $data = $request->validate(['enabled' => 'required|boolean', 'delay_minutes' => 'required|integer|in:0,10,30,60,120', 'subject' => 'required|string|max:250', 'body' => 'required|string|max:20000']);
        $center->save($data, (int) $request->user()->getAuthIdentifier());

        return back()->with('success', '欢迎邮件设置已保存。已有任务的模板和计划时间保持不变。');
    }

    public function cancel(Request $request, string $task, WelcomeMailCenter $center)
    {
        abort_unless(Str::isUuid($task), 404);
        if (! $center->cancel($task, (int) $request->user()->getAuthIdentifier())) {
            return back()->with('error', '该任务已经不可取消，请刷新状态。');
        }

        return back()->with('success', '邮件任务已取消。');
    }
}
