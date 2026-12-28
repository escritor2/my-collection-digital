import { get, set } from 'idb-keyval'
import { useApi } from '~/composables/useApi'

export type ScriptoriumBook = {
  id: number; titulo: string; autor: string; sinopse: string | null
  capa: string | null; generos: string[] | null; capitulos: number
  atualizado_em: string | null; na_estante: boolean
}
export type ChapterMeta = { id: number; number: number; title: string | null; word_count: number }
export type Chapter = ChapterMeta & { paragraphs: string[] | null; content: string | null }

const cacheKey = (userBookId: string | number, numero: number) =>
  `scriptorium:capitulo:${userBookId}:${numero}`

export const useScriptorium = () => {
  const { apiFetch } = useApi()

  const catalogo = (q = '') =>
    apiFetch(`/scriptorium/catalogo${q ? `?q=${encodeURIComponent(q)}` : ''}`)
  const adicionarEstante = (bookId: number) =>
    apiFetch(`/scriptorium/catalogo/${bookId}/estante`, { method: 'POST' })
  const removerEstante = (bookId: number) =>
    apiFetch(`/scriptorium/catalogo/${bookId}/estante`, { method: 'DELETE' })
  const novidades = () => apiFetch('/scriptorium/novidades')
  const marcarNovidadesLidas = () => apiFetch('/scriptorium/novidades/lidas', { method: 'POST' })
  const gerarCodigo = () => apiFetch('/scriptorium/vinculo/codigo', { method: 'POST' })
  const estadoVinculo = () => apiFetch('/scriptorium/vinculo/estado')
  const desvincular = () => apiFetch('/scriptorium/vinculo', { method: 'DELETE' })
  const capitulos = (userBookId: string | number) =>
    apiFetch(`/scriptorium/leitor/${userBookId}/capitulos`)

  /** Capítulo com cache offline (idb-keyval, já usado pela fila offline). */
  const capitulo = async (userBookId: string | number, numero: number) => {
    try {
      const res: any = await apiFetch(`/scriptorium/leitor/${userBookId}/capitulos/${numero}`)
      await set(cacheKey(userBookId, numero), res.data)
      return { ...res.data, offline: false }
    } catch (e) {
      const cached: any = await get(cacheKey(userBookId, numero))
      if (cached) return { ...cached, offline: true }
      throw e
    }
  }

  /** Baixa todos os capítulos p/ ler sem internet. Progresso volta pela fila offline existente. */
  const baixarLivro = async (userBookId: string | number, onProgress?: (feitos: number, total: number) => void) => {
    const res: any = await capitulos(userBookId)
    const lista: ChapterMeta[] = res.data.capitulos
    let feitos = 0
    for (const c of lista) {
      await capitulo(userBookId, c.number)
      onProgress?.(++feitos, lista.length)
    }
    return lista.length
  }

  /** Posição capítulo+parágrafo reaproveitando a rota existente do leitor.
   *  Offline, useApi enfileira mutações de /reader/ na fila já existente. */
  const salvarPosicao = (userBookId: string | number, chapter: number, paragraph: number, percentage: number) =>
    apiFetch(`/reader/${userBookId}/position`, {
      method: 'PUT',
      body: { format: 'chapter', locator: { chapter, paragraph }, percentage },
    })

  const anotar = (userBookId: string | number, body: {
    type: 'bookmark' | 'highlight' | 'note'; chapter: number; paragraph: number
    selected_text?: string; note?: string; color?: string
  }) => apiFetch(`/reader/${userBookId}/annotations`, {
    method: 'POST',
    body: {
      type: body.type,
      locator: { chapter: body.chapter, paragraph: body.paragraph },
      selected_text: body.selected_text, note: body.note, color: body.color,
    },
  })

  const espelharProgresso = (userBookId: string | number, capituloN: number, paragrafo: number) =>
    apiFetch(`/scriptorium/leitor/${userBookId}/progresso`, {
      method: 'POST', body: { capitulo: capituloN, paragrafo },
    }).catch(() => null) // conta não ligada = segue local, sem erro na leitura

  const comentar = (userBookId: string | number, texto: string, capituloN?: number) =>
    apiFetch(`/scriptorium/leitor/${userBookId}/comentarios`, {
      method: 'POST', body: { texto, capitulo: capituloN },
    })
  const avaliar = (userBookId: string | number, estrelas: number) =>
    apiFetch(`/scriptorium/leitor/${userBookId}/avaliacao`, { method: 'POST', body: { estrelas } })
  const perguntarIa = (userBookId: string | number, message: string, history: any[] = []) =>
    apiFetch(`/scriptorium/ai/capitulo/${userBookId}`, { method: 'POST', body: { message, history } })

  return {
    catalogo, adicionarEstante, removerEstante, novidades, marcarNovidadesLidas,
    gerarCodigo, estadoVinculo, desvincular, capitulos, capitulo, baixarLivro,
    salvarPosicao, anotar, espelharProgresso, comentar, avaliar, perguntarIa,
  }
}
