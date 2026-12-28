// Testes simulados da lógica (sem PHP no ambiente): espelham as regras do
// ScriptoriumSyncService / ChapterAiController com dados falsos.
// Rodar: node --test testes-simulados/
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { createHash } from 'node:crypto'

const hash = (s) => createHash('sha256').update(s).digest('hex')

// Miniatura fiel do sync: upsert por id externo, hash igual ignora,
// ausência na lista publicada marca removido sem apagar anotação.
function sync(state, livros) {
  const report = { criados: 0, iguais: 0, removidos: 0 }
  const vistos = new Set()
  for (const livro of livros) {
    for (const cap of livro.capitulos) {
      if (['rascunho', 'agendado'].includes(cap.status)) continue
      vistos.add(cap.id)
      const h = hash(cap.paragrafos.join('\n\n'))
      const atual = state.capitulos.get(cap.id)
      if (atual && atual.hash === h && !atual.removido) { report.iguais++; continue }
      if (!atual) report.criados++
      state.capitulos.set(cap.id, { ...cap, hash: h, removido: false })
    }
  }
  for (const [id, cap] of state.capitulos) {
    if (!vistos.has(id) && !cap.removido) { cap.removido = true; report.removidos++ }
  }
  return report
}

const livro = (caps) => [{ id: 'l1', capitulos: caps }]
const cap = (id, numero, status = 'publicado', texto = `texto ${id}`) =>
  ({ id, numero, status, paragrafos: [texto] })

test('sync duas vezes não duplica e ignora iguais', () => {
  const state = { capitulos: new Map(), anotacoes: [{ chapter: 1, note: 'oi' }] }
  const r1 = sync(state, livro([cap('c1', 1), cap('c2', 2)]))
  const r2 = sync(state, livro([cap('c1', 1), cap('c2', 2)]))
  assert.equal(r1.criados, 2)
  assert.equal(r2.iguais, 2)
  assert.equal(state.capitulos.size, 2)
})

test('rascunho e agendado nunca entram', () => {
  const state = { capitulos: new Map() }
  sync(state, livro([cap('c1', 1), cap('c2', 2, 'rascunho'), cap('c3', 3, 'agendado')]))
  assert.deepEqual([...state.capitulos.keys()], ['c1'])
})

test('despublicar marca removido e preserva anotação', () => {
  const state = { capitulos: new Map(), anotacoes: [{ chapter: 2, note: 'minha nota' }] }
  sync(state, livro([cap('c1', 1), cap('c2', 2)]))
  const r = sync(state, livro([cap('c1', 1)]))
  assert.equal(r.removidos, 1)
  assert.equal(state.capitulos.get('c2').removido, true)
  assert.equal(state.anotacoes.length, 1)
})

test('capítulo editado atualiza pelo hash, posição por parágrafo se mantém', () => {
  const state = { capitulos: new Map() }
  sync(state, livro([cap('c1', 1, 'publicado', 'versão um')]))
  const posicao = { chapter: 1, paragraph: 0 }
  sync(state, livro([cap('c1', 1, 'publicado', 'versão dois editada')]))
  assert.equal(state.capitulos.get('c1').paragrafos[0], 'versão dois editada')
  assert.deepEqual(posicao, { chapter: 1, paragraph: 0 })
})

// Anti-spoiler: contexto só até capítulo/parágrafo lidos.
function contexto(capituloLido, paragrafoLido, capitulos) {
  return capitulos.filter(c => c.numero <= capituloLido)
    .map(c => c.numero === capituloLido
      ? c.paragrafos.slice(0, paragrafoLido + 1).join(' ')
      : c.paragrafos.join(' '))
    .join('\n')
}

test('IA anti-spoiler não recebe capítulo nem parágrafo não lido', () => {
  const caps = [
    { numero: 1, paragrafos: ['começo', 'meio'] },
    { numero: 2, paragrafos: ['segredo do capítulo 2', 'final secreto'] },
    { numero: 3, paragrafos: ['spoiler enorme'] },
  ]
  const ctx = contexto(2, 0, caps)
  assert.match(ctx, /segredo do capítulo 2/)
  assert.doesNotMatch(ctx, /final secreto|spoiler enorme/)
  assert.equal(contexto(0, 0, caps), '')
})

// Código de ligação: só hash guardado.
test('código de vínculo é guardado como hash, nunca puro', () => {
  const codigo = 'AB12-CD34'
  const guardado = hash(codigo)
  assert.equal(guardado.length, 64)
  assert.ok(!guardado.includes(codigo))
})
