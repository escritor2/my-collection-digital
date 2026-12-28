<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useScriptorium, type ScriptoriumBook } from '~/composables/useScriptorium'

definePageMeta({ middleware: 'auth' })

const sx = useScriptorium()
const livros = ref<ScriptoriumBook[]>([])
const busca = ref('')
const loading = ref(true)
const error = ref<string | null>(null)
const novidades = ref<any[]>([])

async function carregar() {
  loading.value = true
  error.value = null
  try {
    const res: any = await sx.catalogo(busca.value)
    livros.value = res.data
  } catch {
    error.value = 'Não consegui carregar o catálogo. A sincronização já rodou no servidor?'
  } finally { loading.value = false }
}

async function alternarEstante(livro: ScriptoriumBook) {
  if (livro.na_estante) { await sx.removerEstante(livro.id); livro.na_estante = false }
  else { await sx.adicionarEstante(livro.id); livro.na_estante = true }
}

onMounted(async () => {
  await carregar()
  try {
    const res: any = await sx.novidades()
    novidades.value = (res.data || []).filter((n: any) => !n.sent_at)
  } catch { /* novidades são opcionais */ }
})
</script>

<template>
  <div class="mx-auto max-w-5xl px-4 py-6">
    <h1 class="mb-1 text-2xl font-semibold">Catálogo do Scriptorium</h1>
    <p class="mb-4 text-sm opacity-70">Livros publicados no Scriptorium. Adicione à estante para ler por capítulo.</p>

    <div v-if="novidades.length" class="mb-4 border p-3">
      <strong>Novidades:</strong>
      <ul class="text-sm">
        <li v-for="n in novidades" :key="n.id">
          Capítulo {{ n.payload?.capitulo }} de “{{ n.payload?.titulo }}” saiu.
        </li>
      </ul>
      <button class="mt-1 text-sm underline"
              @click="sx.marcarNovidadesLidas().then(() => novidades = [])">Marcar como lidas</button>
    </div>

    <form class="mb-4 flex gap-2" @submit.prevent="carregar">
      <input v-model="busca" class="flex-1 border px-2 py-1" placeholder="Buscar título ou autor">
      <button class="border px-3 py-1">Buscar</button>
    </form>

    <p v-if="loading">Carregando…</p>
    <p v-else-if="error" class="text-red-600">{{ error }}</p>
    <p v-else-if="!livros.length">Nenhum livro sincronizado ainda.</p>

    <ul class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
      <li v-for="livro in livros" :key="livro.id" class="border p-3">
        <img v-if="livro.capa" :src="livro.capa" :alt="livro.titulo" class="mb-2 aspect-[2/3] w-full object-cover">
        <h2 class="font-medium">{{ livro.titulo }}</h2>
        <p class="text-sm opacity-70">{{ livro.autor }} · {{ livro.capitulos }} capítulos</p>
        <p v-if="livro.sinopse" class="mt-1 line-clamp-3 text-sm">{{ livro.sinopse }}</p>
        <button class="mt-3 border px-3 py-1" @click="alternarEstante(livro)">
          {{ livro.na_estante ? 'Na estante ✓ (remover)' : 'Adicionar à estante' }}
        </button>
      </li>
    </ul>
  </div>
</template>
