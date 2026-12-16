<script setup>
import AppLayout from '@/Shared/Layouts/AppLayout.vue';
import LegalCard from '@/Shared/Legal/LegalCard.vue';
import LegalCallout from '@/Shared/Legal/LegalCallout.vue';
import { COMPANY } from '@/Shared/company';
import { Head, Link } from '@inertiajs/vue3';

const dadosCategorias = [
    { titulo: 'Dados de cadastro', texto: 'nome, sobrenome, número de telefone, cidade, estado, endereço de e-mail, CPF/CNPJ.' },
    { titulo: 'Dados de navegação', texto: 'dados de geolocalização ao acessar a Loja, preferências e interesses em relação aos produtos/serviços, dados de navegação gerais.' },
    { titulo: 'Dados de pagamento', texto: 'processados por intermediadores seguros, não armazenados diretamente pela KazaKora.' },
    { titulo: 'Cookies', texto: 'necessários para a loja funcionar (sessão, carrinho, segurança), de navegação (um código aleatório criado no primeiro acesso que registra as páginas abertas no site e quantas foram) e do Pixel da Meta (publicidade), carregado desde o primeiro acesso: ao navegar você concorda, conforme os Termos de Uso. Com o seu aceite ao finalizar a compra, a loja também informa à Meta, pelo nosso servidor, os produtos colocados no carrinho e as compras aprovadas, com e-mail, telefone, nome, cidade e CEP embaralhados (hash), para medir os anúncios. Depois desse aceite, a tag do Google Ads (publicidade) também mede as compras vindas dos nossos anúncios no Google. Veja a Política de Cookies.' },
    { titulo: 'Newsletter (Caderno KazaKora)', texto: 'e-mail e nome. Entra quem se inscreve no site (com o aceite e a confirmação pelo link que mandamos por e-mail; inscrição não confirmada é apagada em 30 dias) e quem conclui uma compra na KazaKora: ao comprar, você passa a receber o Caderno KazaKora (matérias do blog e ofertas) por e-mail, por legítimo interesse (LGPD, art. 7º, IX). Guardamos a data e o texto do aceite como prova. Todo e-mail tem o link para sair com 1 clique, e quem sai não é inscrito de novo.' },
    { titulo: 'Registros de acesso', texto: 'endereço IP, data e hora de acesso, guardados por 6 meses em sigilo, por obrigação do Marco Civil da Internet (Lei nº 12.965/14).' },
];

const finalidades = [
    'Processamento e fulfillment de pedidos',
    'Comunicação com o cliente sobre seu pedido',
    'Cumprimento de obrigações legais e regulatórias',
    'Melhoria da experiência de compra',
    'Marketing e promoções: newsletter Caderno KazaKora para clientes (legítimo interesse, com descadastro em 1 clique) e demais comunicações mediante consentimento',
    'Prevenção de fraudes',
];

const direitos = [
    'Confirmação da existência de tratamento de dados',
    'Acesso aos seus dados pessoais',
    'Correção de dados incompletos ou inexatos',
    'Anonimização, bloqueio ou eliminação de dados desnecessários',
    'Portabilidade dos dados',
    'Eliminação dos dados pessoais tratados com consentimento',
    'Revogação do consentimento',
];
</script>

<template>
    <Head title="Política de Privacidade" />

    <AppLayout>
        <div class="mx-auto max-w-[840px] px-4 py-12 md:px-6">
            <p class="font-store-mono text-xs uppercase tracking-wider text-store-fg-faint">
                <Link href="/" class="hover:text-store-accent">Início</Link> / Política de Privacidade
            </p>
            <h1 class="mt-2 font-display text-3xl font-semibold">Política de Privacidade</h1>
            <p class="mt-2 text-sm text-store-fg-muted">Baseada na Lei Geral de Proteção de Dados (Lei nº 13.709/18).</p>

            <div class="mt-8 flex flex-col gap-6">
                <LegalCard title="Introdução">
                    <p>
                        A {{ COMPANY.razaoSocial }}, pessoa jurídica de direito privado, com sede na {{ COMPANY.enderecoCompleto }},
                        inscrita no CNPJ/MF sob o nº {{ COMPANY.cnpj }} ("Lojista" ou "KazaKora") leva a sua privacidade a sério
                        e zela pela segurança e proteção de dados de todos os seus clientes, parceiros, fornecedores e usuários
                        ("Usuários" ou "você") do site {{ COMPANY.site }} e qualquer outro site, loja ou aplicativo operado pelo
                        Lojista (aqui designados, simplesmente, "Loja").
                    </p>
                    <p>
                        Esta Política de Privacidade destina-se a informá-lo sobre o modo como nós utilizamos e divulgamos
                        informações coletadas em suas visitas à nossa Loja e em mensagens que trocamos com você
                        ("Comunicações"). Ao acessar a Loja, enviar comunicações ou fornecer qualquer tipo de dado pessoal,
                        você declara estar ciente com relação aos termos aqui previstos e de acordo com a Política de
                        Privacidade, a qual descreve as finalidades e formas de tratamento de seus dados pessoais que você
                        disponibilizar na Loja.
                    </p>
                </LegalCard>

                <LegalCard title="Dados Coletados">
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div v-for="categoria in dadosCategorias" :key="categoria.titulo">
                            <p class="text-sm font-medium text-store-fg">{{ categoria.titulo }}</p>
                            <p class="mt-1">{{ categoria.texto }}</p>
                        </div>
                    </div>
                </LegalCard>

                <LegalCard title="Finalidades do Tratamento">
                    <ul class="flex flex-col gap-2.5">
                        <li v-for="item in finalidades" :key="item" class="flex items-start gap-2.5">
                            <i class="fas fa-check mt-0.5 shrink-0 text-store-accent"></i>
                            <span>{{ item }}</span>
                        </li>
                    </ul>
                </LegalCard>

                <!-- Checkout "pagamento primeiro" (V2, 15/12/2026): detalhe em docs/checkout-pagamento-primeiro.md. -->
                <LegalCard id="pagamento-primeiro" title="Checkout com pagamento primeiro" class="scroll-mt-28">
                    <p>
                        Nesse checkout pedimos no pagamento só o e-mail (para o comprovante) e o CPF (exigido pelo Pix, pelo cartão e pela nota fiscal).
                        Depois do pagamento, nome, WhatsApp, e-mail e endereço completos são obrigatórios: o pedido só é preparado e enviado depois que você
                        informar nome, contato e endereço completos; se tiver qualquer dificuldade, nosso suporte humano no WhatsApp ajuda você a concluir.
                        Usamos esses dados para emitir a nota fiscal, entregar o pedido e falar com você sobre ele, inclusive com lembretes por e-mail e
                        WhatsApp enquanto os dados não chegam (LGPD, art. 7º, V, execução de contrato). O e-mail e o WhatsApp ficam gravados assim que
                        digitados, para podermos ajudar caso a compra pare no meio.
                    </p>
                </LegalCard>

                <!-- Histórico da conta (pedido do Lira 2026-11-26): admin > Clientes dos sites > linha do tempo.
                     Detalhe técnico: docs/privacidade-e-cookies.md, "Histórico do cliente". -->
                <LegalCard id="historico-da-conta" title="Histórico da sua conta" class="scroll-mt-28">
                    <p>
                        Se você tem conta na Loja (KazaKora ou FerraKora), guardamos o histórico de uso dessa conta para
                        atender você, dar suporte, proteger a conta contra fraude e entender como a Loja é usada (LGPD, art. 7º,
                        V e IX): a data do cadastro e de onde você veio (site, campanha UTM e o tipo de link de anúncio, sem o
                        código do clique), cada entrada e saída da conta, os pedidos de nova senha e as trocas de senha (nunca a
                        senha), as trocas de foto, endereço e dados do perfil (só quais campos mudaram), carrinhos e pedidos, as
                        formas de pagamento escolhidas, os cupons usados e as mensagens de e-mail e WhatsApp sobre seus pedidos.
                    </p>
                    <p>
                        Com o seu aceite de cookies, as páginas que você abre com a conta logada ficam ligadas a ela, com data,
                        hora e o tempo em cada página; na KazaKora, também as páginas que o mesmo navegador abriu antes de você
                        entrar na conta, nos últimos 6 meses. Sem o aceite, guardamos só o horário do acesso, sem a página. Os
                        cliques registrados nas páginas de produto para melhorar o site são anônimos e nunca são ligados a você.
                    </p>
                    <p>
                        Esse histórico só é visto pela administração da Loja, é usado internamente e não é vendido nem passado a
                        terceiros. Entradas, saídas e páginas ficam guardadas por 6 meses; o restante, enquanto a conta existir.
                        Você pode pedir uma cópia ou a exclusão pelo {{ COMPANY.email }}.
                    </p>
                </LegalCard>

                <LegalCard title="Seus Direitos (LGPD)">
                    <ul class="flex flex-col gap-2.5">
                        <li v-for="item in direitos" :key="item" class="flex items-start gap-2.5">
                            <i class="fas fa-shield-halved mt-0.5 shrink-0 text-store-accent"></i>
                            <span>{{ item }}</span>
                        </li>
                    </ul>
                </LegalCard>

                <!-- Captação de dados por cookies (pedido 2026-10-24): o aceite saiu do aviso
                     flutuante e foi para o "Finalizar pedido"; em 2026-10-25 a faixa voltou (OK ou 3 s) e em 2026-10-26 saiu de novo. Detalhe técnico: docs/privacidade-e-cookies.md. -->
                <LegalCard id="cookies" title="Cookies e dados de navegação" class="scroll-mt-28">
                    <p>
                        Cookies são pequenos arquivos que a Loja grava no seu navegador. Usamos três tipos.
                        <strong>Necessários</strong>: mantêm o login, o carrinho, o CEP digitado para calcular o frete e a
                        proteção contra fraudes nos formulários; funcionam desde o primeiro acesso, porque sem eles a Loja não
                        abre o carrinho nem o pagamento (LGPD, art. 7º, V e IX). <strong>Navegação</strong>: um código
                        aleatório de visitante, criado no primeiro acesso e que não leva o seu nome, para registrarmos as
                        páginas abertas no site e quantas foram (LGPD, art. 7º, IX, legítimo interesse).
                        <strong>Publicidade</strong>: o Pixel da Meta (Facebook e Instagram), que mede as visitas, os produtos
                        colocados no carrinho e as compras vindas dos nossos anúncios; é carregado desde o primeiro acesso e
                        pode ser bloqueado ou apagado nas configurações do seu navegador. A tag do Google Ads (Google), que
                        mede as compras vindas dos nossos anúncios no Google, só é carregada depois do aceite registrado ao
                        finalizar a compra.
                    </p>
                    <p>
                        Ao navegar na Loja, você concorda com o uso de cookies e dos seus dados de navegação (LGPD, art. 7º, I),
                        conforme os <Link href="/termos-de-uso" class="font-medium text-store-accent hover:underline">Termos de Uso</Link>.
                        O aceite é registrado pela frase abaixo do botão <strong>Finalizar pedido</strong>; ele libera o aviso à
                        Meta pelo nosso servidor, descrito abaixo. O histórico das páginas abertas no site é registrado desde o primeiro acesso, por legítimo interesse (LGPD, art. 7º, IX), com um código aleatório do próprio site.
                        Como prova do aceite (LGPD, art. 8º, § 2º), guardamos a data, a hora, o endereço IP, o navegador e a
                        versão do texto aceito, por 5 anos.
                    </p>
                    <p>
                        Em toda visita registramos a página aberta, a data e a hora, o endereço IP, o tipo de aparelho
                        (celular, tablet ou computador), o site de onde você veio e a campanha (UTM), sem o restante do
                        endereço. Se você chegou por um link do Facebook ou do Instagram, registramos também o código de clique
                        dessas redes (fbclid). Depois do aceite, registramos também o navegador completo, o código de visitante e
                        o código de clique dos outros anúncios (como gclid), e a Loja passa a avisar a Meta, pelo nosso servidor
                        (API de Conversões), quando você coloca um produto no carrinho ou tem a compra aprovada, com e-mail,
                        telefone, nome, cidade e CEP embaralhados (hash SHA-256): a Meta não recebe o texto desses dados.
                        Se você chegou por um anúncio do Google, o código de clique (gclid) fica na sua sessão, no nosso
                        servidor, e só depois do aceite vira o cookie do Google Ads. Com o aceite, quando a compra é aprovada,
                        a tag do Google Ads informa ao Google o valor e o número do pedido e pode mandar junto e-mail e telefone
                        embaralhados (hash SHA-256), para medir os anúncios; o Google trata esses dados conforme a política
                        de privacidade dele (policies.google.com/privacy).
                        No pagamento, o Mercado Pago pode usar cookies próprios, conforme a política de privacidade dele.
                    </p>
                    <p>
                        Usamos esses dados para a Loja funcionar, prevenir fraudes, saber quais produtos interessam mais, de
                        onde vêm as visitas e medir os nossos anúncios. Não vendemos esses dados. O IP, a data e a hora de
                        cada acesso ficam guardados por 6 meses, em sigilo, por obrigação do Marco Civil da Internet
                        (Lei nº 12.965/14, art. 15); depois disso, IP, navegador e códigos de visitante e de clique são
                        apagados e sobram só números gerais. O cookie de navegação dura 12 meses e os da Meta e do Google até 90 dias.
                    </p>
                    <p>
                        <strong>Mapa de cliques das páginas de produto</strong>: para melhorar as páginas, registramos de forma anônima
                        onde as pessoas clicam (posição na página e nome do botão ou da área, como "foto 2" ou "Comprar"), até onde rolam,
                        a troca de foto ou de variação e o tempo na página. Não usa cookie nem guarda nada no seu aparelho além de um código
                        aleatório que só existe enquanto a aba está aberta; não registra o IP (só o país), nem o que você digita, nem dado
                        pessoal. Esses registros são apagados em 90 dias; depois sobram só totais por dia.
                    </p>
                    <p>
                        Você pode apagar ou bloquear os cookies a qualquer momento nas configurações do seu navegador, e pedir
                        a revogação do consentimento pelo e-mail {{ COMPANY.email }} ou pelo
                        <Link href="/fale-conosco" class="font-medium text-store-accent hover:underline">Fale conosco</Link>
                        (LGPD, art. 8º, § 5º). Sem os cookies necessários o carrinho e o pagamento não funcionam. A lista de
                        cada cookie, com finalidade e duração, está na
                        <Link href="/politica-de-cookies" class="font-medium text-store-accent hover:underline">Política de Cookies</Link>.
                    </p>
                </LegalCard>

                <!-- Exclusão de dados (pedido 2026-10-10): URL pedida pela Meta (WhatsApp)
                     — https://kazakora.com/exclusao-de-dados aponta para cá. -->
                <LegalCard id="exclusao-de-dados" title="Como pedir a exclusão dos seus dados" class="scroll-mt-28">
                    <p>
                        Você pode pedir, a qualquer momento e sem custo, a exclusão dos seus dados pessoais — inclusive das
                        conversas com a KazaKora pelo WhatsApp (LGPD, art. 18, VI).
                    </p>
                    <ol class="flex list-decimal flex-col gap-2 pl-5">
                        <li>
                            Envie o pedido pelo <Link href="/fale-conosco" class="font-medium text-store-accent hover:underline">Fale conosco</Link>
                            com o assunto <strong>"Exclusão de dados"</strong>, ou pelo e-mail {{ COMPANY.email }}, ou pelo WhatsApp {{ COMPANY.whatsappDisplay }}.
                        </li>
                        <li>Informe o nome e o e-mail ou telefone usados na loja ou no WhatsApp, para localizarmos os seus dados.</li>
                        <li>Para sua segurança, podemos pedir uma confirmação de que o pedido é seu antes de excluir.</li>
                        <li>Respondemos em até <strong>15 dias</strong> (LGPD, art. 19), confirmando o que foi excluído.</li>
                    </ol>
                    <p>
                        Excluímos cadastro, endereços, favoritos, carrinho, preferências e conversas. Alguns dados precisam ser
                        guardados por obrigação legal mesmo após o pedido, e ficam bloqueados para qualquer outro uso:
                        notas fiscais e dados de pedidos pelo prazo da legislação fiscal (5 anos) e registros de acesso por
                        6 meses (Marco Civil da Internet, art. 15).
                    </p>
                </LegalCard>

                <LegalCard title="Compartilhamento de Dados">
                    <p>
                        A KazaKora pode compartilhar dados com: provedores de pagamento, transportadoras, provedores de
                        serviços de tecnologia e autoridades públicas, quando exigido por lei.
                    </p>
                    <p class="flex items-start gap-2.5 font-medium text-store-fg">
                        <i class="fas fa-xmark mt-0.5 shrink-0 text-red-500"></i>
                        A KazaKora não vende dados pessoais a terceiros.
                    </p>
                </LegalCard>

                <LegalCard title="Segurança dos Dados">
                    <p>
                        Adotamos medidas técnicas e organizacionais para proteger dados pessoais, incluindo criptografia
                        SSL, controle de acesso, monitoramento e backups regulares.
                    </p>
                    <p class="flex items-start gap-2.5 font-medium text-store-fg">
                        <i class="fas fa-xmark mt-0.5 shrink-0 text-red-500"></i>
                        A plataforma não se destina a pessoas com menos de 18 anos.
                    </p>
                </LegalCard>

                <LegalCard title="Contato e Responsável">
                    <p>
                        Caso pretenda exercer qualquer um dos direitos previstos nesta Política de Privacidade e/ou nas
                        Leis de Proteção de Dados, ou resolver quaisquer dúvidas relacionadas ao Tratamento de seus Dados
                        Pessoais, favor contatar-nos através do e-mail {{ COMPANY.email }}.
                    </p>
                    <dl class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-2">
                        <div><dt class="text-xs text-store-fg-faint">Responsável pelo tratamento</dt><dd class="text-store-fg">{{ COMPANY.responsavelNome }} — CPF {{ COMPANY.responsavelCpf }}</dd></div>
                        <div><dt class="text-xs text-store-fg-faint">Razão Social</dt><dd class="text-store-fg">{{ COMPANY.razaoSocial }}</dd></div>
                        <div><dt class="text-xs text-store-fg-faint">CNPJ</dt><dd class="font-store-mono text-store-fg">{{ COMPANY.cnpj }}</dd></div>
                        <div><dt class="text-xs text-store-fg-faint">Endereço</dt><dd class="text-store-fg">{{ COMPANY.enderecoCompleto }}</dd></div>
                        <div><dt class="text-xs text-store-fg-faint">E-mail</dt><dd class="text-store-fg">{{ COMPANY.email }}</dd></div>
                        <div><dt class="text-xs text-store-fg-faint">WhatsApp</dt><dd class="text-store-fg">{{ COMPANY.whatsappDisplay }}</dd></div>
                        <div><dt class="text-xs text-store-fg-faint">Horário de atendimento</dt><dd class="text-store-fg">{{ COMPANY.horario }}</dd></div>
                        <div><dt class="text-xs text-store-fg-faint">Última atualização</dt><dd class="text-store-fg">26/11/2026</dd></div>
                    </dl>
                    <p class="mt-2">
                        Nossa equipe está sempre disponível durante o horário comercial, inclusive aos sábados, para
                        atender suas solicitações de privacidade e proteção de dados.
                    </p>
                </LegalCard>

                <LegalCallout />
            </div>
        </div>
    </AppLayout>
</template>
