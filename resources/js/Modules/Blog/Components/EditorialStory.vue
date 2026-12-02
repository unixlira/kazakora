<script setup>
import { computed } from 'vue';
import InlineVideo from './InlineVideo.vue';
import ContextualProducts from './ContextualProducts.vue';
import SocialActions from './SocialActions.vue';
import { typeLabel, TYPES, longDate, readingMinutes, paragraphs, blogUrl } from '../blogFormat';
const props=defineProps({post:Object,products:{type:Array,default:()=>[]},comments:{type:Array,default:()=>[]},interaction:{type:Object,default:()=>({})},latest:{type:Array,default:()=>[]},vitrine:{type:Array,default:()=>[]}});
const linked=computed(()=>props.products.length?props.products:props.post.products || []);
const doArtigo=computed(()=>linked.value.length>0);
const produtosColuna=computed(()=>doArtigo.value?linked.value:props.vitrine);
const blocks=computed(()=>paragraphs(props.post.body));
const minutes=computed(()=>readingMinutes(props.post.body));
const commentDate=iso=>longDate(iso);
</script>
<template>
  <article class="article" :class="`type-${post.type}`">
    <!-- Título dentro da coluna principal: a coluna da direita começa na altura dele (Lira 02/12/2026). -->
    <div class="article-layout">
      <div class="article-main">
        <header class="article-head">
          <nav class="crumbs" aria-label="Você está em"><a href="/blog">Caderno</a><span aria-hidden="true">/</span><a :href="blogUrl({ tipo: post.type })">{{ TYPES[post.type]?.section || 'Matérias' }}</a></nav>
          <p class="kicker"><span class="kicker-type">{{ typeLabel(post.type) }}</span><a v-if="post.category" class="kicker-cat" :href="blogUrl({ categoria: post.category })">{{ post.category_name || post.category }}</a></p>
          <h1 class="article-title">{{ post.title }}</h1>
          <p v-if="post.excerpt" class="article-dek">{{ post.excerpt }}</p>
          <p class="article-byline"><span class="byline-name">Redação KazaKora</span><span aria-hidden="true">·</span><time :datetime="post.published_at">{{ longDate(post.published_at) }}</time><span aria-hidden="true">·</span><span>{{ minutes }} min de leitura</span></p>
        </header>
        <InlineVideo v-if="post.video_url" :src="post.video_url" :poster="post.poster_url" :captions="post.captions_url"/>
        <figure v-else-if="post.poster_url" class="article-figure"><img :src="post.poster_url" :alt="post.title" width="960" height="640" fetchpriority="high"></figure>

        <div class="plain-body article-body">
          <template v-for="(para, i) in blocks" :key="i">
            <h2 v-if="para.kind === 'h'" class="body-subhead">{{ para.text }}</h2>
            <p v-else :class="{ 'has-label': para.label }"><strong v-if="para.label" class="body-label">{{ para.label }}:</strong> {{ para.text }}</p>
          </template>
        </div>
        <p v-if="post.source_url" class="article-source">Fonte: <a :href="post.source_url" rel="noopener noreferrer" target="_blank">{{ post.source_name || 'consultar fonte' }}</a></p>

        <div class="article-products-mobile"><ContextualProducts :products="produtosColuna" :label="doArtigo ? 'Nesta matéria' : 'Da loja KazaKora'" :limit="4"/></div>

        <SocialActions :post="post" :interaction="interaction">
          <section id="comentarios" class="comments" aria-labelledby="comments-title">
            <h2 id="comments-title" class="rule-title">Conversa <span class="comments-count">{{ comments.length }}</span></h2>
            <p v-if="!comments.length" class="muted">Ninguém comentou ainda. Conte a sua experiência!</p>
            <ol v-else class="comment-list">
              <li v-for="c in comments" :key="c.id" class="comment">
                <span class="comment-avatar" aria-hidden="true">{{ (c.display_name || '?').trim().charAt(0).toUpperCase() }}</span>
                <div><p class="comment-head"><strong>{{ c.display_name }}</strong><time :datetime="c.created_at">{{ commentDate(c.created_at) }}</time></p><p class="comment-body">{{ c.body }}</p></div>
              </li>
            </ol>
          </section>
        </SocialActions>
      </div>
      <div class="article-aside">
        <section v-if="latest.length" class="aside-news" aria-labelledby="aside-news-title">
          <p id="aside-news-title" class="vitrine-label">Mais notícias</p>
          <ul class="aside-news-list">
            <li v-for="n in latest" :key="n.id">
              <a :href="`/blog/${n.slug}`" class="aside-news-item">
                <span class="aside-news-thumb"><img v-if="n.poster_url" :src="n.poster_url" :alt="n.title" width="64" height="64" loading="lazy"></span>
                <span class="aside-news-text"><span class="aside-news-kicker">{{ typeLabel(n.type) }}</span><span class="aside-news-title">{{ n.title }}</span><time :datetime="n.published_at">{{ longDate(n.published_at) }}</time></span>
              </a>
            </li>
          </ul>
        </section>
        <ContextualProducts :products="produtosColuna" :label="doArtigo ? 'Nesta matéria' : 'Da loja KazaKora'" :note="doArtigo ? 'Produtos citados no texto, à venda na KazaKora.' : ''" :limit="4"/>
      </div>
    </div>
  </article>
</template>
