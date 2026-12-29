/** Shared plain-address formatting; caller chooses only fields already visible to the operator. */
export type AddressLineInput = {
  name?: string | null
  company?: string | null
  phone?: string | null
  address_line_1?: string | null
  address_line_2?: string | null
  city?: string | null
  province_state?: string | null
  country_code?: string | null
  postal_code?: string | null
}

export function shippingAddressLines(addr: AddressLineInput | null | undefined): string[] {
  if (!addr) return []
  const parts = [
    addr.name, addr.company, addr.phone,
    [addr.address_line_1, addr.address_line_2].filter(Boolean).join(', '),
    [addr.city, addr.province_state].filter(Boolean).join(', '),
    [addr.country_code, addr.postal_code].filter(Boolean).join(' '),
  ]
  return parts.filter((p): p is string => typeof p === 'string' && p.trim() !== '')
}
