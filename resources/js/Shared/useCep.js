import { ref } from 'vue';

export function maskCep(value) {
    return (value ?? '')
        .replace(/\D/g, '')
        .slice(0, 8)
        .replace(/^(\d{5})(\d)/, '$1-$2');
}

export function useCep() {
    const loading = ref(false);
    const error = ref(null);

    // ViaCEP com prazo e BrasilAPI de reserva (05/12/2026): no checkout o
    // ViaCEP às vezes demorava ou falhava no celular e a tela mostrava "CEP não
    // encontrado." em vermelho com o frete do mesmo CEP já calculado.
    const buscar = async (url, ms) => {
        const controle = typeof AbortController !== 'undefined' ? new AbortController() : null;
        const prazo = controle ? setTimeout(() => controle.abort(), ms) : null;
        try {
            const response = await fetch(url, controle ? { signal: controle.signal } : {});
            return { ok: response.ok, status: response.status, data: response.ok ? await response.json() : null };
        } finally {
            clearTimeout(prazo);
        }
    };

    const viaCep = async (digits) => {
        const { ok, data } = await buscar(`https://viacep.com.br/ws/${digits}/json/`, 4000);
        if (!ok) throw new Error('viacep');
        if (data?.erro) return null;
        return { street: data.logradouro ?? '', neighborhood: data.bairro ?? '', city: data.localidade ?? '', state: data.uf ?? '' };
    };

    const brasilApi = async (digits) => {
        const { ok, status, data } = await buscar(`https://brasilapi.com.br/api/cep/v2/${digits}`, 4000);
        if (status === 404) return null;
        if (!ok) throw new Error('brasilapi');
        return { street: data.street ?? '', neighborhood: data.neighborhood ?? '', city: data.city ?? '', state: data.state ?? '' };
    };

    async function lookup(cep) {
        const digits = (cep ?? '').replace(/\D/g, '');

        if (digits.length !== 8) {
            return null;
        }

        loading.value = true;
        error.value = null;

        try {
            let achado = null;
            let falhou = 0;
            for (const servico of [viaCep, brasilApi]) {
                try {
                    achado = await servico(digits);
                    if (achado) break;
                } catch {
                    falhou += 1;
                }
            }

            if (!achado) {
                error.value = falhou === 2 ? 'Não foi possível buscar o CEP agora. Preencha o endereço abaixo.' : 'CEP não encontrado.';
                return null;
            }

            return achado;
        } finally {
            loading.value = false;
        }
    }

    return { loading, error, lookup };
}
