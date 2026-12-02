import { createRouter, createWebHistory } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import LoginView from '@/views/LoginView.vue'
import ForgotPasswordView from '@/views/ForgotPasswordView.vue'
import ResetPasswordView from '@/views/ResetPasswordView.vue'
import DashboardView from '@/views/DashboardView.vue'
import UsersView from '@/views/UsersView.vue'
import RolesView from '@/views/RolesView.vue'
import WorkersView from '@/views/WorkersView.vue'
import CreateWorkerView from '@/views/CreateWorkerView.vue'
import InviteWorkerView from '@/views/InviteWorkerView.vue'
import WorkerDetailView from '@/views/WorkerDetailView.vue'
import CustomFieldsView from '@/views/CustomFieldsView.vue'
import EventSettingsView from '@/views/EventSettingsView.vue'
import ShiftsView from '@/views/ShiftsView.vue'
import EventsView from '@/views/EventsView.vue'
import EventDetailView from '@/views/EventDetailView.vue'
import ChatView from '@/views/ChatView.vue'
import WorkConfirmationsView from '@/views/WorkConfirmationsView.vue'
import AccountingSettingsView from '@/views/AccountingSettingsView.vue'

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes: [
    {
      path: '/login',
      name: 'login',
      component: LoginView,
      meta: { public: true },
    },
    {
      path: '/forgot-password',
      name: 'forgot-password',
      component: ForgotPasswordView,
      meta: { public: true },
    },
    {
      path: '/reset-password',
      name: 'reset-password',
      component: ResetPasswordView,
      meta: { public: true },
    },
    {
      path: '/',
      name: 'dashboard',
      component: DashboardView,
    },
    {
      path: '/workers',
      name: 'workers',
      component: WorkersView,
    },
    {
      path: '/workers/invite',
      name: 'workers-invite',
      component: InviteWorkerView,
    },
    {
      path: '/workers/new',
      name: 'workers-new',
      component: CreateWorkerView,
    },
    {
      path: '/workers/:userId',
      name: 'workers-detail',
      component: WorkerDetailView,
    },
    {
      path: '/users',
      name: 'users',
      component: UsersView,
    },
    {
      path: '/roles',
      name: 'roles',
      component: RolesView,
    },
    {
      path: '/custom-fields',
      name: 'custom-fields',
      component: CustomFieldsView,
    },
    {
      path: '/event-settings',
      name: 'event-settings',
      component: EventSettingsView,
    },
    {
      path: '/shifts',
      name: 'shifts',
      component: ShiftsView,
    },
    {
      path: '/events',
      name: 'events',
      component: EventsView,
    },
    {
      path: '/events/:id',
      name: 'event',
      component: EventDetailView,
    },
    {
      path: '/work-confirmations',
      name: 'work-confirmations',
      component: WorkConfirmationsView,
    },
    {
      path: '/accounting-settings',
      name: 'accounting-settings',
      component: AccountingSettingsView,
    },
    {
      path: '/chat',
      name: 'chat',
      component: ChatView,
    },
  ],
})

router.beforeEach((to) => {
  const auth = useAuthStore()

  if (!to.meta.public && !auth.isAuthenticated) {
    return { name: 'login', query: { redirect: to.fullPath } }
  }

  if (to.name === 'login' && auth.isAuthenticated) {
    return { name: 'dashboard' }
  }

  return true
})

export default router
