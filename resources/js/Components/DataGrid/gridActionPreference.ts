/** Stable, code-owned action IDs. Never derive identity from a translated label. */
export type GridActionDefinition = { id: string; label: string; legacyVisible: boolean }
export type GridActionChoice = { id: string; visible: boolean }

/** Missing state is a pre-rollout preference. Once state exists, unknown new
 * definitions are optional and hidden. Unavailable saved IDs remain reserved. */
export function resolveGridActionChoices(definitions: GridActionDefinition[], saved?: GridActionChoice[] | null): GridActionChoice[] {
  const seen = new Set<string>()
  const result: GridActionChoice[] = []
  if (Array.isArray(saved)) for (const item of saved) {
    if (!item || typeof item.id !== 'string' || !/^[A-Za-z0-9_.:-]{1,200}$/.test(item.id) || typeof item.visible !== 'boolean' || seen.has(item.id)) continue
    seen.add(item.id)
    result.push({id:item.id, visible:item.visible})
  }
  for (const definition of definitions) if (!seen.has(definition.id)) {
    seen.add(definition.id)
    result.push({id:definition.id, visible:(saved == null || saved.length > 0) && definition.legacyVisible})
  }
  return result
}

/** Only reorder/filter actions already supplied by the caller's permission and
 * row predicates. An unregistered action retains its original visibility. */
export function orderGridActions<T extends {id?: string}>(actions: T[], definitions: GridActionDefinition[], choices: GridActionChoice[]): T[] {
  const registered = new Set(definitions.map(action => action.id))
  const selected = new Map(choices.map((choice, index) => [choice.id, {index, visible:choice.visible}]))
  const isRegistered = (action: T) => !!action.id && registered.has(action.id)
  const visible = actions.filter(action => !isRegistered(action) || selected.get(action.id!)?.visible === true)
  if (!registered.size) return visible
  // Unregistered callbacks must keep their placement and order. Sort only
  // the slots occupied by the explicitly registered, visible actions.
  const ordered = visible.filter(isRegistered).sort((a,b) =>
    selected.get(a.id!)!.index - selected.get(b.id!)!.index)
  let next = 0
  return visible.map(action => isRegistered(action) ? ordered[next++] : action)
}
