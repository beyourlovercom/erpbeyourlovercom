import assert from 'node:assert/strict'
import { test } from 'vitest'
import { createMailReadCache } from './mailReadCache'

function deferred<T>() {
    let resolve!: (value: T) => void
    let reject!: (reason?: unknown) => void
    const promise = new Promise<T>((yes, no) => { resolve = yes; reject = no })
    return { promise, resolve, reject }
}

test('memory cache is bounded and expires, but each foreground load revalidates', async () => {
    let now = 0, calls = 0
    const cache = createMailReadCache(async id => ({ id, call: ++calls }), { now: () => now, ttlMs: 10, limit: 2 })
    await cache.load('a')
    assert.equal(cache.peek('a')?.call, 1)
    await cache.load('a')
    assert.equal(cache.peek('a')?.call, 2)
    await cache.load('b')
    await cache.load('c')
    assert.equal(cache.peek('a'), undefined)
    assert.equal(cache.peek('b')?.id, 'b')
    now = 11
    assert.equal(cache.peek('b'), undefined)
    assert.equal(cache.peek('c'), undefined)
})

test('prefetch and click share one active request; late cancelled work cannot populate cache', async () => {
    const first = deferred<string>(), second = deferred<string>()
    const seen: AbortSignal[] = []
    const cache = createMailReadCache((id, signal) => {
        seen.push(signal)
        return id === 'a' ? first.promise : second.promise
    })
    const a = cache.load('a')
    assert.equal(cache.load('a'), a)
    const late = assert.rejects(a, /cancelled/)
    await Promise.resolve()
    cache.cancelExcept('b')
    assert.equal(seen[0].aborted, true)
    const b = cache.load('b')
    second.resolve('new')
    assert.equal(await b, 'new')
    first.resolve('stale')
    await late
    assert.equal(cache.peek('a'), undefined)
    assert.equal(cache.peek('b'), 'new')
})

test('session reset aborts flights and cannot restore a previous mailbox', async () => {
    const previous = deferred<string>()
    let old = true
    const cache = createMailReadCache(() => old ? previous.promise : Promise.resolve('new mailbox'))
    const request = cache.load('same-id')
    const rejected = assert.rejects(request, /cancelled/)
    await Promise.resolve()
    cache.clear()
    old = false
    assert.equal(await cache.load('same-id'), 'new mailbox')
    previous.resolve('old mailbox')
    await rejected
    assert.equal(cache.peek('same-id'), 'new mailbox')
})

test('authorization failure purges all previously read and prefetched bodies', async () => {
    let denied = false, count = 0
    const cache = createMailReadCache(async id => {
        if (denied) throw new Error('403')
        return id
    }, { revoked: error => error instanceof Error && error.message === '403', onRevoked: () => { count++ } })
    await cache.load('a')
    await cache.load('b')
    denied = true
    await assert.rejects(cache.load('a'), /403/)
    assert.equal(count, 1)
    assert.equal(cache.peek('a'), undefined)
    assert.equal(cache.peek('b'), undefined)
})

test('stale denial from a closed scope never clears the new session', async () => {
    const previous = deferred<string>()
    let old = true, count = 0
    const cache = createMailReadCache(() => old ? previous.promise : Promise.resolve('new'), {
        revoked: error => error instanceof Error && error.message === '403', onRevoked: () => { count++ },
    })
    const request = cache.load('same-id')
    const rejected = assert.rejects(request, /403/)
    await Promise.resolve()
    cache.clear()
    old = false
    await cache.load('same-id')
    previous.reject(new Error('403'))
    await rejected
    assert.equal(count, 0)
    assert.equal(cache.peek('same-id'), 'new')
})
