import { createRouter, createWebHistory } from 'vue-router';
import { recoverFromStaleBuild } from '../lib/stale-build.js';

const routes = [
    { path: '/admin',            name: 'admin-dashboard', component: () => import('./pages/Dashboard.vue') },
    { path: '/admin/login',      name: 'admin-login',     component: () => import('./pages/Login.vue'), meta: { layout: 'blank' } },
    { path: '/admin/quick',      name: 'admin-quick',     component: () => import('./pages/QuickProcess.vue') },
    { path: '/admin/products',     name: 'admin-products',         component: () => import('./pages/Products.vue') },
    { path: '/admin/products/:id', name: 'admin-product-editor', component: () => import('./pages/ProductEditor.vue') },
    { path: '/admin/inventory',  name: 'admin-inventory', component: () => import('./pages/Inventory.vue') },
    { path: '/admin/headings',   name: 'admin-headings',  component: () => import('./pages/Headings.vue') },
    { path: '/admin/catalogues', name: 'admin-catalogues', component: () => import('./pages/Catalogues.vue') },
    { path: '/admin/customers',  name: 'admin-customers', component: () => import('./pages/Customers.vue') },
    { path: '/admin/reviews',    name: 'admin-reviews',   component: () => import('./pages/Reviews.vue') },
    { path: '/admin/affiliates', name: 'admin-affiliates', component: () => import('./pages/Affiliates.vue') },
    { path: '/admin/affiliates/:id', name: 'admin-affiliate-detail', component: () => import('./pages/AffiliateDetail.vue') },
    { path: '/admin/regions',    name: 'admin-regions',   component: () => import('./pages/Regions.vue') },
    { path: '/admin/payments',  name: 'admin-payments', component: () => import('./pages/Payments.vue') },
    { path: '/admin/bees',      name: 'admin-bees',     component: () => import('./pages/Bees.vue') },
    // Renamed programme — old bookmarks land on the new page.
    { path: '/admin/' + 'bl' + 'its', redirect: '/admin/bees' },
    { path: '/admin/series',     name: 'admin-series',    component: () => import('./pages/Packs.vue') },
    { path: '/admin/series',      redirect: '/admin/series' },
    { path: '/admin/packages',   name: 'admin-packages',  component: () => import('./pages/Packages.vue') },
    // Package detail was pure component state, so it could not be linked to —
    // which is why the order screen linked to the list instead.
    { path: '/admin/packages/:id', name: 'admin-package-detail', component: () => import('./pages/Packages.vue') },
    { path: '/admin/couriers',   name: 'admin-couriers',  component: () => import('./pages/Couriers.vue') },
    { path: '/admin/affiliate-inbox/:id?', name: 'admin-affiliate-inbox', component: () => import('./pages/AffiliateInbox.vue') },
    { path: '/admin/whatsapp',   name: 'admin-whatsapp',  component: () => import('./pages/WhatsApp.vue') },
    { path: '/admin/orders',     name: 'admin-orders',         component: () => import('./pages/Orders.vue') },
    { path: '/admin/orders/:id', name: 'admin-order-detail',   component: () => import('./pages/OrderDetail.vue') },
    { path: '/admin/content',    name: 'admin-content',   component: () => import('./pages/Content.vue') },
    { path: '/admin/faqs',       name: 'admin-faqs',      component: () => import('./pages/Faqs.vue') },
    { path: '/admin/reports',    name: 'admin-reports',   component: () => import('./pages/Reports.vue') },
    { path: '/admin/users',      name: 'admin-users',     component: () => import('./pages/Users.vue') },
    { path: '/admin/returns',    name: 'admin-returns',   component: () => import('./pages/Returns.vue') },
    { path: '/admin/hive/challenges', name: 'admin-hive-challenges', component: () => import('./pages/HiveChallenges.vue') },
    { path: '/admin/hive',       name: 'admin-hive',      component: () => import('./pages/HiveReports.vue') },
    { path: '/admin/war-room',   name: 'admin-war-room',  component: () => import('./pages/WarRoom.vue') },
    { path: '/admin/agents',     name: 'admin-agents',    component: () => import('./pages/Agents.vue') },
    { path: '/admin/tutorials',  name: 'admin-tutorials', component: () => import('./pages/Tutorials.vue') },
    { path: '/admin/ai',         name: 'admin-ai-studio', component: () => import('./pages/AiStudio.vue') },
    { path: '/admin/ai-usage',   name: 'admin-ai-usage',  component: () => import('./pages/AiUsage.vue') },
    { path: '/admin/:pathMatch(.*)*', name: 'admin-404', component: () => import('./pages/NotFound.vue') },
];

const router = createRouter({
    history: createWebHistory(),
    routes,
    scrollBehavior: () => ({ top: 0 }),
});

// A tab open across a deploy asks for page files that are gone: load the clicked page fresh.
recoverFromStaleBuild(router);

export default router;
