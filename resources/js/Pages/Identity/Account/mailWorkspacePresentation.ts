/** Text only: values come from the mail worker's inert MIME projection, not raw HTML. */
export function mailSnippet(value: string): string {
    return value?.split(/\r?\n/).find((line) => line.trim())?.trim() ?? ''
}

export function makeMailQuote(sender: string, sentAt: string, text: string, attribution = mailQuoteAttribution(sender, sentAt)): string {
    const original = text?.replace(/\r\n?/g, '\n').trim()
    if (!original) return ''
    // Trim long originals only; never discard the user's typed body or decode entity literals.
    const maxBytes = 30_000
    const encoder = new TextEncoder()
    const lines: string[] = []
    let used = 0
    let truncated = false
    for (const line of original.split('\n')) {
        const quoted = line ? '> ' + line : '>'
        const bytes = encoder.encode(quoted).length + 1
        if (used + bytes > maxBytes) {
            // Clip at a Unicode character boundary, even for unusually long lines.
            const remaining = maxBytes - used - 1
            if (remaining > 0) {
                let partial = ''
                for (const char of quoted) {
                    const charSize = encoder.encode(char).length
                    if (used + charSize >= maxBytes) break
                    partial += char
                    used += charSize
                }
                if (partial) lines.push(partial)
            }
            truncated = true
            break
        }
        used += bytes
        lines.push(quoted)
    }
    return [attribution,
        ...lines, ...(truncated ? ['> [其余引用已省略]'] : [])].join('\n')
}

export function mailQuoteAttribution(sender: string, sentAt: string): string {
    const headerPart = (value: string) => (value ?? '').replace(/[\r\n]+/g, ' ').trim()
    const who = headerPart(sender)
    const when = headerPart(sentAt)
    return when && who ? when + '，' + who + ' 写道：' : (who || when) ? (who || when) + ' 写道：' : '原邮件：'
}

/** The forwarding envelope is derived only from the selected source, not the new recipient. */
export function mailForwardAttribution(sender: string, sentAt: string, subject: string): string {
    const line = (v: string) => (v ?? '').replace(/[\r\n]+/g, ' ').trim()
    return ['---------- Forwarded message ----------',
        'From: ' + line(sender), 'Date: ' + line(sentAt), 'Subject: ' + line(subject)].join('\n')
}

/** Remove one composer-generated marker per line for HTML only. Preserve literal source markers. */
export function forwardPlainBody(quote: string, attribution: string): string {
    const body = quote.startsWith(attribution+'\n') ? quote.slice(attribution.length+1) : quote
    return body.split('\n').map(line => line === '>' ? '' : line.startsWith('> ') ? line.slice(2) : line).join('\n')
}

export function appendMailQuote(body: string, quote: string): string {
    const result = quote && body.trim() ? body + '\n\n' + quote : body
    if (new TextEncoder().encode(result).length > 250_000) {
        throw new Error('邮件正文及引用超过 250 KB；请缩短正文或取消引用。')
    }
    return result
}

export function mailSenderPresentation(account: { address: string; enabled: boolean; send: boolean; support_readonly?: boolean; send_address?: string }, uncertain = false) {
    const support = account.support_readonly === true
    const vita = support && account.send_address === 'vita@beyourlover.com' && account.send && account.enabled
    const write = account.send && account.enabled && (!support || (vita && !uncertain))
    return {
        write, forward: write && (!support || vita), showOutbox: !support || vita,
        address: vita ? 'vita@beyourlover.com' : account.address, vita,
    }
}
