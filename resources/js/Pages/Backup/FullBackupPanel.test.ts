import { mount, flushPromises } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import FullBackupPanel from './FullBackupPanel.vue'

const ok = (runs: unknown[]) => ({ok:true,json:async()=>({runs})})
const queued = {id:7,state:'queued',createdAt:'2026-12-08T00:00:00Z',filename:null,size:null,downloadable:false,error:null}
const ready = {...queued,state:'ready',filename:'byl-erp-full-20261208-000000.tar.zst.enc',size:1234,downloadable:true}
afterEach(() => { vi.unstubAllGlobals(); vi.useRealTimers() })

describe('Local full backup', () => {
  it('creates a queued task then displays the real completed state and repeatable download', async () => {
    vi.useFakeTimers()
    const fetcher = vi.fn().mockResolvedValueOnce(ok([]))
      .mockResolvedValueOnce({status:202,json:async()=>({run:queued})})
      .mockResolvedValueOnce(ok([ready]))
    vi.stubGlobal('fetch',fetcher)
    const w=mount(FullBackupPanel)
    try {
      await flushPromises()
      await w.get('button').trigger('click'); await flushPromises()
      expect(fetcher).toHaveBeenLastCalledWith('/settings/backup/full',expect.objectContaining({method:'POST'}))
      expect(w.text()).toContain('等待后台处理')
      expect(w.get('button').attributes('disabled')).toBeDefined()
      expect(w.find('a[download]').exists()).toBe(false)
      await vi.advanceTimersByTimeAsync(3000); await flushPromises()
      expect(w.text()).toContain('已完成')
      expect(w.get('a[download]').attributes('href')).toBe('/settings/backup/full/7/download')
      expect(w.get('a[download]').attributes('download')).toBe(ready.filename)
    } finally { w.unmount() }
  })

  it('reloads persisted state and does not create a new backup on mount', async () => {
    const fetcher=vi.fn().mockResolvedValue(ok([ready]))
    vi.stubGlobal('fetch',fetcher)
    const w=mount(FullBackupPanel)
    try {
      await flushPromises()
      expect(w.find('a[download]').exists()).toBe(true)
      expect(fetcher).toHaveBeenCalledTimes(1)
      expect(fetcher).toHaveBeenCalledWith('/settings/backup/full',expect.not.objectContaining({method:'POST'}))
    } finally { w.unmount() }
  })
})

