const reasons: Record<string,string> = {
    reply_target_missing: '原邮件没有有效回复地址，请核对原邮件。',
    reply_target_ambiguous: '原邮件包含多个或不明确的回复地址，请核对原邮件后单独写信。',
    reply_target_invalid: '原邮件回复地址格式不正确，请核对原邮件。',
    reply_target_changed: '回复地址与原邮件不一致，请重新打开原邮件确认。',
    reply_source_denied: '服务未获得原邮件读取权限，请管理员检查。',
    reply_parent_missing: '原邮件不在已授权收件箱中，请先同步邮件。',
    reply_parent_invalid: '原邮件标识或格式无法验证，请核对原邮件。',
    sender_credentials_unavailable: '发件服务凭据不可用，请管理员检查。',
    sender_identity_invalid: '发件身份验证未通过，请管理员检查。',
    recipient_not_authorized: '收件地址不在当前发送授权内。',
    authorization_denied: '发件服务权限校验失败，请管理员检查。',
    message_invalid: '邮件内容或格式未通过校验，请检查后重新编辑。',
    queue_expired: '排队超过有效时间，未发送。',
    interrupted: '发送过程被中断，结果不确定，请先核对收件情况。',
    smtp_connect: '无法连接腾讯 SMTP 服务，请管理员检查连接。',
    smtp_helo: '腾讯 SMTP 握手失败，请管理员检查。',
    smtp_login: '腾讯 SMTP 登录失败，请管理员检查发件配置。',
    smtp_mail: '腾讯 SMTP 拒绝发件地址，请管理员检查。',
    smtp_rcpt: '腾讯 SMTP 拒绝收件地址，请核对地址或服务限制。',
    smtp_data: '腾讯 SMTP 邮件提交阶段未确认成功，请核对发送状态。',
}
type ReplyDetail = { from: string; to:string; reply_target?: string | null; reply_target_error?: string | null }
export function replyRecipient(m: ReplyDetail | undefined, direction: string, vita: boolean): { recipient:string; warning:string } {
    if (!m) return { recipient:'',warning:'请先读取原邮件。' }
    if (vita && direction === 'sent') return {recipient:'',warning:'Vita 回复仅关联已授权收件箱原邮件；请返回原来信或单独写信。'}
    if (direction !== 'sent' && (vita || m.reply_target !== undefined || m.reply_target_error !== undefined)) {
        if (typeof m.reply_target === 'string' && m.reply_target && !m.reply_target_error)
            return {recipient:m.reply_target,warning:''}
        return {recipient:'',warning:reasons[m.reply_target_error || ''] || '尚未取得原邮件回复地址，请重新打开原邮件。'}
    }
    const value=direction==='sent'?m.to:m.from
    return {recipient:value.match(/<([^<>]+)>/)?.[1] || value,warning:''}
}
export function sendFailureText(reason?: string|null, code?: number|null, state?: string): string {
    if (state!=='failed'&&state!=='uncertain')return ''
    const text=reasons[reason || ''] || '该历史记录未保存详细失败原因。'
    return text+(reason?.startsWith('smtp_')&&Number.isInteger(code)&&Number(code)>=400&&Number(code)<=599?'（SMTP '+code+'）':'')+(state==='uncertain'?' 结果不确定，请先核实，切勿直接重复发送。':'')
}
