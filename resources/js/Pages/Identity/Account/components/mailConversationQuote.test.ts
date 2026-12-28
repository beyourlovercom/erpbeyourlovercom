import {describe,it,expect} from 'vitest'
import {splitConversationQuote} from './mailConversationQuote'
describe('conservative trailing quote folding',()=>{
 it('keeps all plain text and folds only a trailing recognizable quote',()=>{
  const value=splitConversationQuote({text:'Latest message\n\n> Previous message\n> Extra\n'})
  expect(value.plain).toBe('Latest message\n')
  expect(value.quotePlain).toBe('> Previous message\n> Extra\n')
  expect(splitConversationQuote({text:'> Leading quotation\nStill main'}).quotePlain).toBe('')
 })
 it('preserves the complete authorized HTML tail for explicit read',()=>{
  const value=splitConversationQuote({body_html:'<p>New</p><blockquote><p>Old <b>format</b></p></blockquote>'})
  expect(value.html).toBe('<p>New</p>')
  expect(value.quoteHtml).toContain('<b>format</b>')
  expect(splitConversationQuote({body_html:'<blockquote>Not a separate quotation</blockquote>'}).quoteHtml).toBe('')
  expect(splitConversationQuote({body_html:'<p>New</p><blockquote>Old</blockquote>Further text'}).quoteHtml).toBe('')
 })
})
