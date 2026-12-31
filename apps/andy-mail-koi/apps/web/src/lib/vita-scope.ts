export const vitaScoped = import.meta.env.BASE_URL === '/vita/'
export function vitaApiPath(path: string): string {
  return vitaScoped && path.startsWith('/api/') ? '/vita' + path : path
}
export function vitaPagePath(path: string): string {
  return vitaScoped && path.startsWith('/') && !path.startsWith('//') ? '/vita' + path : path
}
export function scopeStorageKey(key: string): string {
  return vitaScoped ? 'andy-vita-v12:' + key : key
}
