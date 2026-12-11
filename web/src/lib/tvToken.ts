import { createContext, useContext } from 'react'

/** Token do aparelho da TV, para as imagens protegidas do painel (1.35). */
export const TvTokenContext = createContext<string | null>(null)
export const useTvToken = () => useContext(TvTokenContext)
