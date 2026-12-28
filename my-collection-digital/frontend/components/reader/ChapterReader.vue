<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref } from 'vue'
import { useApi } from '~/composables/useApi'
import { useScriptorium, type Chapter, type ChapterMeta } from '~/composables/useScriptorium'

const props = defineProps<{ userBookId: string }>()
const { apiFetch } = useApi()
const sx = useScriptorium()

const loading = ref(true)
const error = ref<string | null>(null)
const offline = ref(false)
const titulo = ref('')
const lista = ref<ChapterMeta[]>([])
const atual = ref<Chapter | null>(null)
const anterior = ref<number | null>(null)
const proximo = ref<number | null>(null)
const paragrafoAtual = ref(0)
const annotations = ref<any[]>([])
const download = ref<string | null>(null)
const comentario = ref('')
const aviso = ref<string | null>(null)
const pergunta = ref('')
const respostaIa = ref<string | null>(null)
let saveTimer: ReturnType<typeof setTimeout> | null = null
let observer: IntersectionObserver | null = null

const paragrafos = computed<string[]>(() =>
  atual.value?.paragraphs?.length
    ? atual.value.paragraphs
    : (atual.value?.content || '').split(/\n{2,}/).filter(Boolean))
const percentual = computed(() => {
  if (!atual.value || !lista.value.length) return 0
  const idx = lista.value.findIndex(c => c.number === atual.value!.number)
  const frac = paragrafos.value.length ? paragrafoAtual.value / paragrafos.value.length : 0
  return Math.min(100, ((idx + frac) / lista.value.length) * 100)
})
const anotacoesDoCapitulo = computed(() =>
  annotations.value.filter(a => a.locator?.chapter === atual.value?.number))

async function abrir(numero: number, irParaParagrafo = 0) {
  loading.value = true
  error.value = null
  try {
    const data = await sx.capitulo(props.userBookId, numero)
    atual.value = data.capitulo
    anterior.value = data.anterior
    proximo.value = data.proximo
    offline.value = !!data.offline
    paragrafoAtual.value = Math.min(irParaParagrafo, Math.max(0, paragrafos.value.length - 1))
    await nextTick()
    document.querySelector(`[data-paragrafo="${paragrafoAtual.value}"]`)
      ?.scrollIntoView({ block: 'start' })
    observarParagrafos()
    salvar()
  } catch {
    error.value = 'Não consegui abrir este capítulo. Se já baixou o livro, confira a conexão e tente de novo.'
  } finally {
    loading.value = false
  }
}

function observarParagrafos() {
  observer?.disconnect()
  observer = new IntersectionObserver((entries) => {
    for (const e of entries) {
      if (e.isIntersecting) {
        paragrafoAtual.value = Number((e.target as HTMLElement).dataset.paragrafo || 0)
        salvar()
      }
    }
  }, { rootMargin: '-40% 0px -55% 0px' })
  document.querySelectorAll('[data-paragrafo]').forEach(el => observer!.observe(el))
}

function salvar() {
  if (!atual.value) return
  if (saveTimer) clearTimeout(saveTimer)
  saveTimer = setTimeout(() => {
    sx.salvarPosicao(props.userBookId, atual.value!.number, paragrafoAtual.value, percentual.value)
      .catch(() => {}) // offline: useApi já enfileirou
    sx.espelharProgresso(props.userBookId, atual.value!.number, paragrafoAtual.value)
  }, 800)
}

async function destacar(paragrafo: number, texto: string) {
  const note = window.prompt('Anotação (opcional):') ?? undefined
  const res: any = await sx.anotar(props.userBookId, {
    type: note ? 'note' : 'highlight', chapter: atual.value!.number,
    paragraph: paragrafo, selected_text: texto.slice(0, 500), note,
  })
  if (res?.data) annotations.value.unshift(res.data)
}

async function baixar() {
  download.value = 'Baixando…'
  try {
    const total = await sx.baixarLivro(props.userBookId,
      (f, t) => { download.value = `Baixando ${f}/${t} capítulos…` })
    download.value = `${total} capítulos salvos para ler offline.`
  } catch { download.value = 'Falha ao baixar. Tente com conexão.' }
}

async function enviarComentario() {
  if (!comentario.value.trim() || !atual.value) return
  try {
    await sx.comentar(props.userBookId, comentario.value.trim(), atual.value.number)
    comentario.value = ''
    aviso.value = 'Comentário publicado no Scriptorium.'
  } catch (e: any) {
    aviso.value = e?.data?.message || 'Não deu para comentar agora (conta ligada?).'
  }
}

async function avaliar(estrelas: number) {
  try { await sx.avaliar(props.userBookId, estrelas); aviso.value = `Avaliação de ${estrelas} estrelas salva.` }
  catch { aviso.value = 'Não deu para avaliar agora.' }
}

async function perguntar() {
  if (!pergunta.value.trim()) return
  respostaIa.value = 'Pensando só no que você já leu…'
  try {
    const res: any = await sx.perguntarIa(props.userBookId, pergunta.value.trim())
    respostaIa.value = res.data.reply
  } catch { respostaIa.value = 'IA indisponível agora.' }
}

onMounted(async () => {
  try {
    const [caps, reader]: any[] = await Promise.all([
      sx.capitulos(props.userBookId),
      apiFetch(`/reader/${props.userBookId}`),
    ])
    titulo.value = caps.data.user_book?.book?.title || ''
    lista.value = caps.data.capitulos
    annotations.value = reader.data.annotations || []
    const pos = reader.data.position
    const startChapter = pos?.format === 'chapter' ? pos.locator?.chapter : lista.value[0]?.number
    const startParagraph = pos?.format === 'chapter' ? (pos.locator?.paragraph || 0) : 0
    if (startChapter) await abrir(startChapter, startParagraph)
    else { error.value = 'Nenhum capítulo publicado ainda.'; loading.value = false }
  } catch {
    error.value = 'Não consegui carregar o livro.'
    loading.value = false
  }
})
onUnmounted(() => { observer?.disconnect(); if (saveTimer) clearTimeout(saveTimer) })
</script>

<template>
  <div class="mx-auto max-w-3xl px-4 py-6">
    <header class="mb-4 flex flex-wrap items-center gap-3">
      <h1 class="text-xl font-semibold">{{ titulo }}</h1>
      <span v-if="offline" class="text-sm opacity-70">lendo offline</span>
      <button class="ml-auto underline" @click="baixar">Baixar p/ offline</button>
    </header>
    <p v-if="download" class="mb-2 text-sm">{{ download }}</p>
    <p v-if="error" class="text-red-600">{{ error }}</p>
    <p v-else-if="loading">Carregando…</p>

    <template v-if="atual">
      <nav class="mb-4 flex items-center gap-2">
        <select :value="atual.number" @change="abrir(Number(($event.target as HTMLSelectElement).value))">
          <option v-for="c in lista" :key="c.id" :value="c.number">
            Capítulo {{ c.number }}{{ c.title ? ` — ${c.title}` : '' }}
          </option>
        </select>
        <span class="text-sm opacity-70">{{ percentual.toFixed(0) }}% do livro</span>
      </nav>

      <h2 class="mb-4 text-lg font-medium">
        Capítulo {{ atual.number }}<span v-if="atual.title"> — {{ atual.title }}</span>
      </h2>
      <article class="space-y-4 leading-relaxed">
        <p v-for="(p, i) in paragrafos" :key="i" :data-paragrafo="i"
           :class="{ 'bg-yellow-100/40': anotacoesDoCapitulo.some(a => a.locator?.paragraph === i) }"
           @dblclick="destacar(i, p)">{{ p }}</p>
      </article>
      <p class="mt-2 text-xs opacity-60">Toque duas vezes num parágrafo para destacar/anotar.</p>

      <nav class="mt-8 flex justify-between">
        <button :disabled="!anterior" class="underline disabled:opacity-40"
                @click="anterior && abrir(anterior)">← Anterior</button>
        <button :disabled="!proximo" class="underline disabled:opacity-40"
                @click="proximo && abrir(proximo)">Próximo →</button>
      </nav>

      <section v-if="anotacoesDoCapitulo.length" class="mt-8">
        <h3 class="font-medium">Suas anotações neste capítulo</h3>
        <ul class="mt-2 space-y-2 text-sm">
          <li v-for="a in anotacoesDoCapitulo" :key="a.id">
            <em>{{ a.selected_text }}</em><span v-if="a.note"> — {{ a.note }}</span>
          </li>
        </ul>
      </section>

      <section class="mt-8 space-y-3 border-t pt-4">
        <div class="flex items-center gap-1">
          <span class="mr-2 text-sm">Avaliar:</span>
          <button v-for="n in 5" :key="n" class="text-xl" @click="avaliar(n)">☆</button>
        </div>
        <div class="flex gap-2">
          <input v-model="comentario" class="flex-1 border px-2 py-1"
                 placeholder="Comentar (aparece no Scriptorium)" @keyup.enter="enviarComentario">
          <button class="border px-3 py-1" @click="enviarComentario">Enviar</button>
        </div>
        <div class="flex gap-2">
          <input v-model="pergunta" class="flex-1 border px-2 py-1"
                 placeholder="Perguntar à IA (só sobre o que já leu, sem spoiler)" @keyup.enter="perguntar">
          <button class="border px-3 py-1" @click="perguntar">Perguntar</button>
        </div>
        <p v-if="respostaIa" class="whitespace-pre-wrap text-sm">{{ respostaIa }}</p>
        <p v-if="aviso" class="text-sm">{{ aviso }}</p>
      </section>
    </template>
  </div>
</template>
