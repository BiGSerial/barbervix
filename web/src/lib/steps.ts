export type StepState = 'done' | 'current' | 'todo'

/** Estado de cada passo a partir do índice atual. */
export function stepStates(titles: string[], current: number): { title: string; state: StepState }[] {
  return titles.map((title, i) => ({ title, state: i < current ? 'done' : i === current ? 'current' : 'todo' }))
}
