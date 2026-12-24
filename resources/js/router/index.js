import { installChunkRecovery } from './chunkRecovery';
import { createRouter, createWebHistory } from 'vue-router';

// Middleware
import middlewarePipeline from './middleware/middlewarePipeline';
import auth from './middleware/auth';
import admin from './middleware/admin';
import onboarding from './middleware/onboarding';
import onboardingNotCompleted from './middleware/onboardingNotCompleted';

// Components
import About from '../views/General/About.vue';
import CreateAccount from '../views/Account/CreateAccount.vue';
import ForgotPassword from '../views/Auth/ForgotPassword.vue';
import ResetPassword from '../views/Auth/ResetPassword.vue';

import Leaderboard from '../views/General/Leaderboards/Leaderboard.vue';
import References from '../views/Academic/References.vue';
import Welcome from '../views/Welcome/Welcome.vue';
import Terms from '../views/General/Terms.vue';
import Privacy from '../views/General/Privacy.vue';
import Changelog from '../views/General/Changelog.vue';
import Timeline from '../views/General/Timeline.vue';
import Locations from '../views/Locations/Locations.vue';
import Profile from '../views/Profile/Profile.vue';
import PublicProfile from '../views/Profile/PublicProfile.vue';
import OnboardingWelcome from '../views/Onboarding/OnboardingWelcome.vue';
import Celebration from '../views/Onboarding/Celebration.vue';

const GlobalMap = () => import('../views/Maps/GlobalMap.vue');
const Upload = () => import('../views/Upload/Upload.vue');
const Uploads = () => import('../views/User/Uploads/Uploads.vue');
const AddTags = () => import('../views/General/Tagging/v2/AddTags.vue');
const TeamsHub = () => import('../views/Teams/TeamsHub.vue');
const CreateTeam = () => import('../views/Teams/CreateTeam.vue');
const ParticipantEntry = () => import('../views/Teams/ParticipantEntry.vue');
const ParticipantWorkspace = () => import('../views/Teams/ParticipantWorkspace.vue');

const routes = [
    // Public routes
    {
        path: '/about',
        name: 'About',
        component: About,
    },
    {
        path: '/changelog',
        name: 'Changelog',
        component: Changelog,
    },
    {
        path: '/timeline',
        name: 'Timeline',
        component: Timeline,
    },
    {
        path: '/terms',
        name: 'Terms',
        component: Terms,
    },
    {
        path: '/privacy',
        name: 'Privacy',
        component: Privacy,
    },
    {
        path: '/locations',
        name: 'locations.global',
        component: Locations,
    },
    {
        path: '/locations/country/:id',
        name: 'locations.country',
        component: Locations,
        props: (route) => ({ type: 'country', id: route.params.id }),
    },
    {
        path: '/locations/state/:id',
        name: 'locations.state',
        component: Locations,
        props: (route) => ({ type: 'state', id: route.params.id }),
    },
    {
        path: '/locations/city/:id',
        name: 'locations.city',
        component: Locations,
        props: (route) => ({ type: 'city', id: route.params.id }),
    },
{
        path: '/global',
        name: 'GlobalMap',
        component: GlobalMap,
    },
    {
        path: '/leaderboard',
        name: 'Leaderboard',
        component: Leaderboard,
    },
    {
        path: '/references',
        name: 'References',
        component: References,
    },
    {
        path: '/',
        name: 'Welcome',
        component: Welcome,
    },
    {
        path: '/signup',
        name: 'CreateAccount',
        component: CreateAccount,
    },
    {
        path: '/password/reset',
        name: 'ForgotPassword',
        component: ForgotPassword,
    },
    {
        path: '/password/reset/:token',
        name: 'ResetPassword',
        component: ResetPassword,
    },
    // Onboarding routes (no onboarding guard — these ARE the onboarding flow)
    // onboardingNotCompleted redirects completed users back to /upload
    {
        path: '/onboarding',
        name: 'Onboarding',
        component: OnboardingWelcome,
        meta: {
            middleware: [auth, onboardingNotCompleted],
        },
    },
    {
        path: '/onboarding/upload',
        name: 'OnboardingUpload',
        component: Upload,
        props: { onboarding: true },
        meta: {
            middleware: [auth, onboardingNotCompleted],
        },
    },
    {
        path: '/onboarding/tag',
        name: 'OnboardingTag',
        component: AddTags,
        props: { onboarding: true },
        meta: {
            middleware: [auth, onboardingNotCompleted],
        },
    },
    {
        path: '/onboarding/complete',
        name: 'OnboardingComplete',
        component: Celebration,
        meta: {
            middleware: [auth],
        },
    },
    // Auth Routes
    {
        path: '/tag',
        name: 'AddTags',
        component: AddTags,
        meta: {
            middleware: [auth, onboarding],
        },
    },
    {
        path: '/upload',
        name: 'Upload',
        component: Upload,
        meta: {
            middleware: [auth, onboarding],
        },
    },
    {
        path: '/uploads',
        name: 'Uploads',
        component: Uploads,
        meta: {
            middleware: [auth, onboarding],
        },
    },
    {
        path: '/teams',
        name: 'Teams',
        component: TeamsHub,
        meta: {
            middleware: [auth, onboarding],
        },
    },
    {
        path: '/teams/create',
        name: 'CreateTeam',
        component: CreateTeam,
        meta: {
            middleware: [auth, onboarding],
        },
    },
    {
        path: '/profile',
        name: 'Profile',
        component: Profile,
        meta: {
            middleware: [auth, onboarding],
        },
    },
    {
        path: '/profile/:id',
        name: 'PublicProfile',
        component: PublicProfile,
    },
    {
        path: '/session',
        name: 'ParticipantEntry',
        component: ParticipantEntry,
    },
    {
        path: '/session/workspace',
        name: 'ParticipantWorkspace',
        component: ParticipantWorkspace,
    },
    {
        path: '/settings',
        redirect: '/profile?tab=settings',
    },
    {
        path: '/admin',
        redirect: { name: 'AdminQueue' },
    },
    {
        path: '/admin/redis/:userId?',
        name: 'AdminRedis',
        component: () => import('../views/Admin/Redis.vue'),
        meta: {
            middleware: [admin],
        },
    },
    {
        path: '/admin/queue',
        name: 'AdminQueue',
        component: () => import('../views/Admin/AdminQueue.vue'),
        meta: {
            middleware: [admin],
        },
    },
    {
        path: '/admin/tags',
        name: 'AdminTags',
        component: () => import('../views/Admin/AdminTags.vue'),
        meta: { middleware: [admin], superadmin: true },
    },
    {
        path: '/admin/users',
        name: 'AdminUsers',
        component: () => import('../views/Admin/AdminUsers.vue'),
        meta: {
            middleware: [admin],
        },
    },
];

const router = createRouter({
    history: createWebHistory(),
    routes,
});

installChunkRecovery(router);

router.beforeEach((to, from, next) => {
    if (!to.meta.middleware) return next();

    const middleware = to.meta.middleware;

    const context = { to, from, next };

    return middleware[0]({
        ...context,
        next: middlewarePipeline(context, middleware, 1),
    });
});

export default router;
