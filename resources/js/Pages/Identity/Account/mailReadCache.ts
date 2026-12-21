/** Short-lived, in-memory cache. The caller must bind this to one authenticated
 * mailbox session and revalidate on every click; it is never a permission grant.
 * No storage API, attachment transfer or background polling lives here. */
type Entry<T> = { value: T; expires: number }
type Flight<T> = { controller: AbortController; promise: Promise<T> }
export function createMailReadCache<T>(
    request: (id: string, signal: AbortSignal) => Promise<T>,
    options: { ttlMs?: number; limit?: number; now?: () => number; revoked?: (error: unknown) => boolean; onRevoked?: () => void } = {},
) {
    const limit = Math.max(1, options.limit ?? 6)
    const ttl = options.ttlMs ?? 30_000
    const now = options.now ?? Date.now
    const entries = new Map<string, Entry<T>>()
    const flights = new Map<string, Flight<T>>()
    let epoch = 0

    function peek(id: string): T | undefined {
        const entry = entries.get(id)
        if (!entry) return undefined
        entries.delete(id)
        if (entry.expires <= now()) return undefined
        entries.set(id, entry)
        return entry.value
    }

    function cancelExcept(id?: string) {
        for (const [key, flight] of flights) {
            if (key === id) continue
            flights.delete(key)
            flight.controller.abort()
        }
    }
    function clear() {
        epoch++
        cancelExcept()
        entries.clear()
    }

    function load(id: string): Promise<T> {
        const existing = flights.get(id)
        if (existing) return existing.promise
        const controller = new AbortController()
        const generation = epoch
        const promise = Promise.resolve().then(async () => {
            if (controller.signal.aborted || generation !== epoch) throw new Error('Mail read cancelled')
            try {
                const value = await request(id, controller.signal)
                if (controller.signal.aborted || generation !== epoch) throw new Error('Mail read cancelled')
                entries.delete(id)
                entries.set(id, { value, expires: now() + ttl })
                while (entries.size > limit) entries.delete(entries.keys().next().value!)
                return value
            } catch (error) {
                // Only a denial from the currently authenticated scope can revoke it.
                if (generation === epoch && options.revoked?.(error)) {
                    clear()
                    options.onRevoked?.()
                }
                throw error
            }
        }).finally(() => {
            if (flights.get(id)?.controller === controller) flights.delete(id)
        })
        flights.set(id, { controller, promise })
        return promise
    }
    return { peek, load, clear, cancelExcept }
}
