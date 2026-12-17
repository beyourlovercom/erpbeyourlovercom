<!doctype html><html lang="zh-CN"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}"><title>Support 邮件待归类</title>
<main><h1>Support 邮件待归类</h1><p>这里只显示邮件索引。请在腾讯企业邮箱查看正文和附件。</p>
<nav><a href="/exmail/support-triage">待归类</a> · <a href="/exmail/support-triage?view=all">全部索引（可撤回关联）</a></nav>
@forelse ($index as $mail)
<details data-message="{{ $mail->id }}"><summary>{{ $mail->subject ?: '（无主题）' }} · {{ $mail->direction === 'inbox' ? '收到' : '已发送' }} · {{ gmdate('Y-m-d H:i', $mail->received_at) }} UTC</summary>
<label>关联类型 <select><option value="orders">客户订单</option><option value="tickets">客服工单</option></select></label>
<label>搜索 <input type="search" maxlength="100" placeholder="订单／工单编号或客户姓名"></label>
<button type="button" data-op="search">搜索</button><button type="button" data-op="list">已关联</button>
<p aria-live="polite" data-feedback></p><ul data-results></ul>
</details>
@empty
<p>暂时没有可归类的邮件。</p>
@endforelse
{{ $index->links() }}
</main><script src="/support-mail-triage.js" defer></script></html>
