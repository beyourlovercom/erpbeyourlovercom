import { computed, ref } from 'vue'
import { resolveGridActionChoices, type GridActionChoice, type GridActionDefinition } from './gridActionPreference'

/** Explicit per-view action IDs; row callbacks and authorization stay with the caller. */
export function useGridActions(registry: () => GridActionDefinition[]) {
  const definitions = computed(registry)
  const choices = ref<GridActionChoice[]>(resolveGridActionChoices(definitions.value))
  return {
    definitions,
    setChoices(value: GridActionChoice[]) { choices.value = value },
    renderer: {
      getActionDefinitions: () => definitions.value,
      getActionChoices: () => choices.value,
    },
  }
}

/** Only call for an operation already visible before V2.1. New optional actions
 * must explicitly opt out of the historical baseline. */
export const existingGridAction = (id: string, label: string): GridActionDefinition => ({id, label, legacyVisible: true})
