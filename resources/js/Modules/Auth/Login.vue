<script setup>
import CampoSenha from '@/Shared/Components/CampoSenha.vue';
import AuthLayout from '@/Shared/Layouts/AuthLayout.vue';
import InputError from '@/Shared/Components/InputError.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';

const props = defineProps({
    authPrefix: { type: String, default: '' },
    canResetPassword: {
        type: Boolean,
        default: false,
    },
    // Veio do app de celular das conversas: "Lembrar de mim" já marcado.
    lembrarPadrao: {
        type: Boolean,
        default: false,
    },
});

const form = useForm({
    email: '',
    password: '',
    remember: props.lembrarPadrao,
});

const inputClass = 'mt-1 w-full rounded-lg border border-store-border-strong bg-store-bg-raised px-3 py-2 text-sm focus:border-store-accent focus:outline-none focus:ring-1 focus:ring-store-accent';

const submit = () => {
    form.post(`${props.authPrefix}/entrar`, {
        onFinish: () => form.reset('password'),
    });
};
</script>

<template>
    <Head title="Entrar" />

    <AuthLayout :auth-prefix="authPrefix">
        <h1 class="font-display text-xl font-semibold">Entrar</h1>

        <form class="mt-6 space-y-4" @submit.prevent="submit">
            <div>
                <label for="email" class="block text-sm font-medium">E-mail</label>
                <input
                    id="email"
                    v-model="form.email"
                    type="email"
                    required
                    autofocus
                    autocomplete="username"
                    :class="inputClass"
                >
                <InputError :message="form.errors.email" />
            </div>

            <div>
                <label for="password" class="block text-sm font-medium">Senha</label>
                <CampoSenha
                    id="password"
                    v-model="form.password"
                    required
                    autocomplete="current-password"
                    :class="inputClass" />
                <InputError :message="form.errors.password" />
            </div>

            <div class="flex items-center justify-between text-sm">
                <label class="flex items-center gap-2">
                    <input v-model="form.remember" type="checkbox">
                    Lembrar-me
                </label>

                <Link v-if="canResetPassword && !authPrefix" href="/esqueci-senha" class="font-medium text-store-accent hover:underline">
                    Esqueceu a senha?
                </Link>
            </div>

            <button
                type="submit"
                :disabled="form.processing"
                class="w-full rounded-lg bg-store-accent py-2.5 font-medium text-store-accent-contrast transition-colors hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50"
            >
                Entrar
            </button>
        </form>

        <p v-if="!authPrefix" class="mt-6 text-center text-sm text-store-fg-muted">
            Não tem uma conta?
            <Link href="/cadastro" class="font-medium text-store-accent hover:underline">Cadastre-se</Link>
        </p>
    </AuthLayout>
</template>
