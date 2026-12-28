<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue'
import { useScriptorium } from '~/composables/useScriptorium'

definePageMeta({ middleware: 'auth' })

const sx = useScriptorium()
const vinculado = ref(false)
const codigo = ref<string | null>(null)
const expira = ref<string | null>(null)
const aviso = ref<string | null>(null)
let poll: ReturnType<typeof setInterval> | null = null

async function checar() {
  try {
    const res: any = await sx.estadoVinculo()
    vinculado.value = !!res.data.vinculado
    if (vinculado.value && poll) { clearInterval(poll); poll = null; codigo.value = null }
  } catch { /* tela segue utilizável */ }
}

async function gerar() {
  const res: any = await sx.gerarCodigo()
  codigo.value = res.data.codigo
  expira.value = res.data.expira_em
  aviso.value = 'Confirme este código logado no Scriptorium. Nenhuma senha é compartilhada.'
  if (poll) clearInterval(poll)
  poll = setInterval(checar, 5000)
}

async function desligar() {
  await sx.desvincular()
  vinculado.value = false
  aviso.value = 'Conta desligada. Sua estante e anotações locais continuam aqui.'
}

onMounted(checar)
onUnmounted(() => { if (poll) clearInterval(poll) })
</script>

<template>
  <div class="mx-auto max-w-xl px-4 py-6">
    <h1 class="mb-2 text-2xl font-semibold">Conta do Scriptorium</h1>
    <p class="mb-4 text-sm opacity-80">
      Ligar as contas faz estante, progresso, comentários e avaliação valerem
      nos dois apps. A ligação é por código confirmado logado — sua senha
      nunca sai de nenhum dos dois.
    </p>
    <template v-if="vinculado">
      <p class="mb-3">Conta ligada ✓</p>
      <button class="border px-3 py-1" @click="desligar">Desligar conta</button>
    </template>
    <template v-else>
      <button class="border px-3 py-1" @click="gerar">Gerar código de ligação</button>
      <div v-if="codigo" class="mt-4 border p-4 text-center">
        <p class="text-3xl font-bold tracking-widest">{{ codigo }}</p>
        <p class="mt-1 text-sm opacity-70">Válido até {{ expira }}. Confirme no Scriptorium.</p>
      </div>
    </template>
    <p v-if="aviso" class="mt-3 text-sm">{{ aviso }}</p>
  </div>
</template>
