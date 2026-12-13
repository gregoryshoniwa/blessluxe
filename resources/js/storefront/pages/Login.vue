<script>
import { api } from '../../lib/api.js';
import { authStore } from '../auth-store.js';
import { wishlist } from '../wishlist-store.js';
import SocialSignIn from '../components/SocialSignIn.vue';

export default {
    name: 'LoginPage',
    components: { SocialSignIn },
    data() {
        return {
            email: '',
            password: '',
            remember: true,
            submitting: false,
            error: '',
        };
    },
    computed: {
        nextPath() {
            return this.$route.query.next || '/account';
        },
        // Sent back by a sign-in with Google or Facebook that was cancelled or failed.
        oauthError() {
            return typeof this.$route.query.error === 'string' ? this.$route.query.error : '';
        },
    },
    methods: {
        async submit() {
            this.submitting = true;
            this.error = '';
            try {
                await api.post('/api/account/login', {
                    email: this.email,
                    password: this.password,
                    remember: this.remember,
                });
                // Re-detect auth so any guest wishlist items get merged into
                // the customer's account before we navigate away.
                try { await wishlist.boot(); } catch { /* don't block login */ }
                // The header outlives this page; tell it a member just arrived
                // so members-only menu entries appear without a reload.
                await authStore.refresh();
                this.$router.push(this.nextPath);
            } catch (e) {
                this.error = e.payload?.error
                    || (e.payload?.errors && Object.values(e.payload.errors)[0]?.[0])
                    || 'Sign-in failed. Check your email and password.';
            } finally {
                this.submitting = false;
            }
        },
    },
};
</script>

<template>
    <div class="min-h-[70vh] flex items-center justify-center px-[5%] py-12">
        <div class="w-full max-w-md">
            <div class="text-center mb-8">
                <p class="font-script text-3xl text-gold">Welcome back</p>
                <h1 class="font-display text-3xl tracking-widest uppercase">Sign In</h1>
            </div>
            <form @submit.prevent="submit" class="bg-white border border-gold/10 p-8 space-y-4">
                <p v-if="oauthError" class="text-sm text-red-600 bg-red-50 border border-red-200 px-3 py-2">{{ oauthError }}</p>
                <!-- One tap first: it signs in or opens an account, and comes back here. -->
                <SocialSignIn :next="nextPath" />
                <div class="flex items-center gap-3 text-[10px] tracking-widest uppercase text-black/40">
                    <span class="flex-1 h-px bg-black/10"></span>
                    <span>or with your email</span>
                    <span class="flex-1 h-px bg-black/10"></span>
                </div>
                <input v-model="email" type="email" placeholder="Email" required class="w-full border border-black/15 px-4 py-3" autocomplete="email" />
                <input v-model="password" type="password" placeholder="Password" required class="w-full border border-black/15 px-4 py-3" autocomplete="current-password" />
                <label class="flex items-center gap-2 text-xs text-black/60">
                    <input type="checkbox" v-model="remember" /> Remember me on this device
                </label>
                <p v-if="error" class="text-sm text-red-600">{{ error }}</p>
                <button
                    type="submit"
                    :disabled="submitting"
                    class="w-full bg-gold text-white py-3 text-xs font-semibold tracking-[0.3em] uppercase hover:bg-gold-dark transition-colors disabled:opacity-50"
                >
                    {{ submitting ? 'Signing in…' : 'Sign In' }}
                </button>


                <p class="text-center text-xs text-black/60">
                    No account?
                    <router-link :to="`/account/signup?next=${encodeURIComponent(nextPath)}`" class="text-gold underline">Create one</router-link>
                </p>
                <p class="text-center text-xs">
                    <router-link to="/account/forgot" class="text-black/55 hover:text-gold transition-colors">Forgot your password?</router-link>
                </p>
            </form>
        </div>
    </div>
</template>
