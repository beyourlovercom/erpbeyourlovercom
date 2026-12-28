/** Text only: values come from the mail worker's inert MIME projection, not raw HTML. */
export function mailSnippet(value: string): string {
    return value?.split(/\r?\n/).find((line) => line.trim())?.trim() ?? ''
}

export function makeMailQuote(sender: string, sentAt: string, text: string, attribution = mailQuoteAttribution(sender, sentAt)): string {
    const original = text?.replace(/\r\n?/g,'\n')
    if(!original?.trim())return ''
    // Preserve the source. The final composer enforces the unchanged 250 KB
    // limit and asks the operator to remove/shorten a quote instead of silently clipping it.
    return [attribution,...original.split('\n').map(line=>line?'> '+line:'>')].join('\n')
}

export function mailQuoteAttribution(sender: string, sentAt: string): string {
    const headerPart = (value: string) => (value ?? '').replace(/[\r\n]+/g, ' ').trim()
    const who = headerPart(sender)
    const when = headerPart(sentAt)
    return when && who ? when + '，' + who + ' 写道：' : (who || when) ? (who || when) + ' 写道：' : '原邮件：'
}

export function mailForwardAttribution(sender:string,sentAt:string,subject:string,recipient:string=''):string {
    const line=(v:string)=>(v??'').replace(/[\r\n]+/g,' ').trim()
    return ['---------- Forwarded message ----------','From: '+line(sender),'Date: '+line(sentAt),'Subject: '+line(subject),'To: '+line(recipient)].join('\n')
}
/** HTML only: strip exactly the composer-generated quote marker, retaining literal source markers. */
export function plainQuoteBody(quote:string,attribution:string):string {
    const body=quote.startsWith(attribution+'\n')?quote.slice(attribution.length+1):quote
    return body.split('\n').map(line=>line==='>'?'':line.startsWith('> ')?line.slice(2):line).join('\n')
}

export function appendMailQuote(body: string, quote: string): string {
    const result = quote && body.trim() ? body + '\n\n' + quote : body
    if (new TextEncoder().encode(result).length > 250_000) {
        throw new Error('邮件正文及引用超过 250 KB；请缩短正文或取消引用。')
    }
    return result
}

export function mailSenderPresentation(account: { address: string; enabled: boolean; send: boolean; support_readonly?: boolean; send_address?: string }) {
    const support = account.support_readonly === true
    const vita = support && account.send_address === 'vita@beyourlover.com' && account.send && account.enabled
    const write = account.send && account.enabled && (!support || vita)
    return {
        write, forward: write && (!support || vita), showOutbox: !support || vita,
        address: vita ? 'vita@beyourlover.com' : account.address, vita,
    }
}
