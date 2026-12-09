<script>
import { analytics, choose } from '../analytics.js';

/** The one question before Google Analytics is loaded. Shown until answered; never when no tag is configured. */
export default {
    name: 'ConsentBar',
    data() { return { analytics }; },
    methods: { choose },
};
</script>

<template>
    <div v-if="analytics.available && analytics.choice === null" role="region" aria-label="Analytics" class="fixed bottom-0 inset-x-0 z-[60] bg-black text-white">
        <div class="max-w-[1600px] mx-auto px-[5%] py-3 flex flex-wrap items-center gap-x-6 gap-y-2">
            <p class="text-sm flex-1 min-w-[16rem]">
                May we use Google Analytics to see which pages are visited, so we can improve the shop? Nothing is switched on unless you say OK.
                <router-link to="/privacy" class="underline whitespace-nowrap">Privacy policy</router-link>
            </p>
            <div class="flex gap-2">
                <button class="border border-white/40 px-5 min-h-11 text-sm tracking-wide" @click="choose(false)">No thanks</button>
                <button class="bg-gold text-white px-6 min-h-11 text-sm tracking-wide" @click="choose(true)">OK</button>
            </div>
        </div>
    </div>
</template>
