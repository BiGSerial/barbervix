/** Formatação de centavos em reais (só exibição; os valores vêm prontos do servidor). */
export const brl = (cents: number) => (cents / 100).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' })
export const brlShort = (cents: number) => (cents >= 100_000
  ? `R$ ${(cents / 100_000).toLocaleString('pt-BR', { maximumFractionDigits: 1 })} mil`
  : brl(cents))
