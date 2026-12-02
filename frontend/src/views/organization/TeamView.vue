<script setup lang="ts">
import PageHeader from '@/components/layout/PageHeader.vue'
import { dateText } from '@/lib/dates'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Crown, FolderKanban, LogOut, MoreHorizontal, RotateCw, UserMinus, X } from 'lucide-vue-next'
import { computed, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import MemberProjectsDialog from '@/components/organization/MemberProjectsDialog.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { api, errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { useProjects } from '@/lib/projects'
import { assignableRoles, roles } from '@/lib/roles'
import { useAuth, type Role } from '@/stores/auth'

interface Member { id: string; role: Role; user: { id: string; name: string; email: string }; two_factor_enabled: boolean; joined_at: string; all_projects: boolean; project_ids: string[] }
interface Invitation { id: string; email: string; role: Role; status: 'pending' | 'expired'; invited_by: string | null; expires_at: string }

const auth = useAuth()
const router = useRouter()
const queries = useQueryClient()
const org = computed(() => auth.organization!)
const canManage = computed(() => auth.can('members.manage'))
const isOwner = computed(() => org.value.role === 'owner')

const { data: members, isPending: membersLoading } = useQuery({
  queryKey: computed(() => ['members', org.value.id]),
  queryFn: async () => (await api.get<{ data: Member[] }>(`/api/v1/organizations/${org.value.id}/members`)).data.data,
})
const { data: invitations } = useQuery({
  queryKey: computed(() => ['invitations', org.value.id]),
  queryFn: async () => (await api.get<{ data: Invitation[] }>(`/api/v1/organizations/${org.value.id}/invitations`)).data.data,
  enabled: canManage,
})
const withoutTwoStep = computed(() => (members.value ?? []).filter((m) => !m.two_factor_enabled).length)
const refresh = () => Promise.all([queries.invalidateQueries({ queryKey: ['members'] }), queries.invalidateQueries({ queryKey: ['invitations'] })])
const initials = (name: string) => name.split(/\s+/).map((w) => w[0]).slice(0, 2).join('').toUpperCase()
const isMe = (m: Member) => m.user.id === auth.user?.id
const plural = (n: number | undefined, word: string) => (n === undefined ? '–' : `${n} ${word}${n === 1 ? '' : 's'}`)
const date = dateText

async function run(action: () => Promise<unknown>, success: string): Promise<boolean> {
  try {
    await action()
    toast.success(success)
    await refresh()
    return true
  } catch (error) {
    const fields = fieldErrors(error)
    toast.error(fields ? Object.values(fields)[0]! : errorMessage(error))
    return false
  }
}

const changeRole = (m: Member, role: Role) =>
  run(() => api.patch(`/api/v1/organizations/${org.value.id}/members/${m.id}`, { role }), `${m.user.name} is now ${roles[role].label}`)

// Which projects a member (role "member") works in.
const { projects } = useProjects(computed(() => org.value.id))
const projectNames = (m: Member) => (m.all_projects ? 'All projects' : projects.value.filter((p) => m.project_ids.includes(p.id)).map((p) => p.name).join(', '))
const scoping = ref<Member | null>(null)
const scopeOpen = ref(false)
const savingScope = ref(false)
async function saveScope(all: boolean, ids: string[]): Promise<void> {
  const m = scoping.value!
  savingScope.value = true
  if (await run(() => api.put(`/api/v1/organizations/${org.value.id}/members/${m.id}/projects`, { all_projects: all, project_ids: ids }), `Projects for ${m.user.name} saved`)) scopeOpen.value = false
  savingScope.value = false
}

// One confirmation dialog for removing, leaving and handing over ownership.
const confirm = reactive({ open: false, title: '', description: '', label: '', destructive: true, action: async () => {} })
function ask(kind: 'remove' | 'leave' | 'transfer', m: Member): void {
  const texts = {
    remove: [`Remove ${m.user.name}?`, `They lose access to ${org.value.name} at once. You can invite them again later.`, 'Remove', true],
    leave: [`Leave ${org.value.name}?`, 'You lose access at once. Someone with the right role has to invite you to come back.', 'Leave', true],
    transfer: [`Make ${m.user.name} the owner?`, 'They get full control, including billing details and handing ownership on. You become an admin.', 'Hand over ownership', false],
  } as const
  const [title, description, label, destructive] = texts[kind]
  Object.assign(confirm, { open: true, title, description, label, destructive, action: async () => {
    if (kind === 'transfer') {
      if (await run(() => api.post(`/api/v1/organizations/${org.value.id}/transfer-ownership`, { member_id: m.id }), `${m.user.name} now owns ${org.value.name}`)) await auth.fetchUser()
      return
    }
    if (await run(() => api.delete(`/api/v1/organizations/${org.value.id}/members/${m.id}`), kind === 'leave' ? `You left ${org.value.name}` : `${m.user.name} was removed`) && kind === 'leave') {
      await auth.fetchUser()
      await queries.invalidateQueries({ queryKey: ['organizations'] })
      await router.push('/')
    }
  } })
}

const invite = reactive({ email: '', role: 'member' as Role })
const inviteErrors = ref<FieldErrors>({})
const inviting = ref(false)
async function sendInvite(): Promise<void> {
  inviting.value = true
  inviteErrors.value = {}
  try {
    await api.post(`/api/v1/organizations/${org.value.id}/invitations`, invite)
    toast.success(`Invitation sent to ${invite.email}`)
    invite.email = ''
    await refresh()
  } catch (error) {
    inviteErrors.value = fieldErrors(error) ?? {}
    if (!Object.keys(inviteErrors.value).length) toast.error(errorMessage(error))
  } finally {
    inviting.value = false
  }
}
const resend = (i: Invitation) => run(() => api.post(`/api/v1/organizations/${org.value.id}/invitations/${i.id}/resend`), `A new link was sent to ${i.email}`)
const revoke = (i: Invitation) => run(() => api.delete(`/api/v1/organizations/${org.value.id}/invitations/${i.id}`), `Invitation for ${i.email} withdrawn`)
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Team">
      <template #description>{{ org.name }} · {{ plural(members?.length, 'member') }}<template v-if="invitations?.length">, {{ invitations.length }} invited</template></template>
    </PageHeader>

    <div class="flex flex-wrap items-start gap-5">
      <div class="flex min-w-0 flex-[999_1_560px] flex-col gap-5">
        <section class="overflow-hidden rounded-[22px] border bg-card">
          <div class="p-5">
            <SectionHeader title="Members" hint="People who can sign in to this organization.">
              <span v-if="withoutTwoStep" class="rounded-full bg-warning px-3 py-1.5 text-[13px] font-semibold whitespace-nowrap text-warning-foreground">
                {{ withoutTwoStep }} without two-step sign-in
              </span>
            </SectionHeader>
          </div>
          <div class="hidden overflow-x-auto sm:block">
            <table class="w-full border-collapse text-sm">
              <thead>
                <tr class="bg-muted text-left text-[13px] text-muted-foreground">
                  <th class="px-5 py-2.5 font-medium">Member</th>
                  <th class="px-2.5 py-2.5 font-medium">Role</th>
                  <th class="px-2.5 py-2.5 font-medium">Two-step sign-in</th>
                  <th class="px-2.5 py-2.5 font-medium">Joined</th>
                  <th class="px-5 py-2.5"><span class="sr-only">Actions</span></th>
                </tr>
              </thead>
              <tbody>
                <tr v-if="membersLoading"><td colspan="5" class="px-5 py-4"><Skeleton class="h-9 w-full" /></td></tr>
                <tr v-for="m in members ?? []" :key="m.id" class="border-t">
                  <td class="px-5 py-3">
                    <div class="flex items-center gap-3">
                      <span class="flex size-9 shrink-0 items-center justify-center rounded-xl bg-secondary text-[13px] font-bold text-secondary-foreground">{{ initials(m.user.name) }}</span>
                      <span class="min-w-0 flex-1">
                        <span class="block truncate font-semibold">{{ m.user.name }}<span v-if="isMe(m)" class="font-normal text-muted-foreground"> (you)</span></span>
                        <span class="block truncate text-[13px] text-muted-foreground">{{ m.user.email }}</span>
                        <span v-if="m.role === 'member' && !m.all_projects" class="block truncate text-xs text-muted-foreground">Projects: {{ projectNames(m) }}</span>
                      </span>
                    </div>
                  </td>
                  <td class="px-2.5 py-3">
                    <Select v-if="canManage && m.role !== 'owner' && !isMe(m)" :model-value="m.role" @update:model-value="(r) => changeRole(m, r as Role)">
                      <SelectTrigger class="h-8 w-32" :aria-label="`Role of ${m.user.name}`"><SelectValue /></SelectTrigger>
                      <SelectContent>
                        <SelectItem v-for="r in assignableRoles" :key="r" :value="r">{{ roles[r].label }}</SelectItem>
                      </SelectContent>
                    </Select>
                    <span v-else class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold" :class="m.role === 'owner' ? 'bg-sidebar text-sidebar-primary' : 'bg-secondary text-secondary-foreground'">
                      <Crown v-if="m.role === 'owner'" class="size-3" aria-hidden="true" />{{ roles[m.role].label }}
                    </span>
                  </td>
                  <td class="px-2.5 py-3 text-[13px] font-semibold" :class="m.two_factor_enabled ? 'text-success-foreground' : 'text-warning-foreground'">{{ m.two_factor_enabled ? 'On' : 'Off' }}</td>
                  <td class="px-2.5 py-3 text-[13px] text-muted-foreground">{{ date(m.joined_at) }}</td>
                  <td class="px-5 py-3 text-right">
                    <DropdownMenu v-if="(isMe(m) && m.role !== 'owner') || (!isMe(m) && m.role !== 'owner' && (canManage || isOwner))">
                      <DropdownMenuTrigger as-child>
                        <Button variant="ghost" size="icon" :aria-label="`Actions for ${m.user.name}`"><MoreHorizontal /></Button>
                      </DropdownMenuTrigger>
                      <DropdownMenuContent align="end">
                        <DropdownMenuItem v-if="isMe(m)" @select="ask('leave', m)"><LogOut />Leave organization</DropdownMenuItem>
                        <template v-else>
                          <DropdownMenuItem v-if="isOwner" @select="ask('transfer', m)"><Crown />Make owner</DropdownMenuItem>
                          <DropdownMenuItem v-if="canManage && m.role === 'member'" @select="scoping = m; scopeOpen = true"><FolderKanban />Projects…</DropdownMenuItem>
                          <DropdownMenuSeparator v-if="isOwner && canManage" />
                          <DropdownMenuItem v-if="canManage" class="text-destructive" @select="ask('remove', m)"><UserMinus />Remove</DropdownMenuItem>
                        </template>
                      </DropdownMenuContent>
                    </DropdownMenu>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <!-- Phones: each member as a block — who, then role, two-step and joined, then the actions. -->
          <ul class="divide-y border-t sm:hidden">
            <li v-if="membersLoading" class="px-4 py-4"><Skeleton class="h-12 w-full" /></li>
            <li v-for="m in members ?? []" :key="m.id" class="flex flex-col gap-2.5 px-4 py-3.5">
              <div class="flex min-w-0 items-center gap-3">
                <span class="flex size-9 shrink-0 items-center justify-center rounded-xl bg-secondary text-[13px] font-bold text-secondary-foreground">{{ initials(m.user.name) }}</span>
                <span class="min-w-0 flex-1">
                  <span class="block truncate font-semibold">{{ m.user.name }}<span v-if="isMe(m)" class="font-normal text-muted-foreground"> (you)</span></span>
                  <span class="block truncate text-[13px] text-muted-foreground">{{ m.user.email }}</span>
                        <span v-if="m.role === 'member' && !m.all_projects" class="block truncate text-xs text-muted-foreground">Projects: {{ projectNames(m) }}</span>
                </span>
                <DropdownMenu v-if="(isMe(m) && m.role !== 'owner') || (!isMe(m) && m.role !== 'owner' && (canManage || isOwner))">
                  <DropdownMenuTrigger as-child>
                    <Button variant="ghost" size="icon" :aria-label="`Actions for ${m.user.name}`"><MoreHorizontal /></Button>
                  </DropdownMenuTrigger>
                  <DropdownMenuContent align="end">
                    <DropdownMenuItem v-if="isMe(m)" @select="ask('leave', m)"><LogOut />Leave organization</DropdownMenuItem>
                    <template v-else>
                      <DropdownMenuItem v-if="isOwner" @select="ask('transfer', m)"><Crown />Make owner</DropdownMenuItem>
                      <DropdownMenuItem v-if="canManage && m.role === 'member'" @select="scoping = m; scopeOpen = true"><FolderKanban />Projects…</DropdownMenuItem>
                      <DropdownMenuSeparator v-if="isOwner && canManage" />
                      <DropdownMenuItem v-if="canManage" class="text-destructive" @select="ask('remove', m)"><UserMinus />Remove</DropdownMenuItem>
                    </template>
                  </DropdownMenuContent>
                </DropdownMenu>
              </div>
              <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5 pl-12 text-[13px]">
                <Select v-if="canManage && m.role !== 'owner' && !isMe(m)" :model-value="m.role" @update:model-value="(r) => changeRole(m, r as Role)">
                  <SelectTrigger class="h-8 w-32" :aria-label="`Role of ${m.user.name}`"><SelectValue /></SelectTrigger>
                  <SelectContent>
                    <SelectItem v-for="r in assignableRoles" :key="r" :value="r">{{ roles[r].label }}</SelectItem>
                  </SelectContent>
                </Select>
                <span v-else class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold" :class="m.role === 'owner' ? 'bg-sidebar text-sidebar-primary' : 'bg-secondary text-secondary-foreground'">
                  <Crown v-if="m.role === 'owner'" class="size-3" aria-hidden="true" />{{ roles[m.role].label }}
                </span>
                <span class="font-semibold" :class="m.two_factor_enabled ? 'text-success-foreground' : 'text-warning-foreground'">Two-step {{ m.two_factor_enabled ? 'on' : 'off' }}</span>
                <span class="text-muted-foreground">Joined {{ date(m.joined_at) }}</span>
              </div>
            </li>
          </ul>
        </section>

        <section v-if="canManage && invitations?.length" class="rounded-[22px] border bg-card p-5">
          <SectionHeader title="Pending invitations" hint="Sent but not accepted yet. Links work for 7 days.">
            <span class="rounded-full bg-secondary px-3 py-1.5 text-[13px] font-semibold text-secondary-foreground">{{ invitations.length }} pending</span>
          </SectionHeader>
          <ul class="mt-3">
            <li v-for="i in invitations" :key="i.id" class="flex flex-wrap items-center gap-3 border-t py-2.5 text-sm">
              <span class="min-w-0 flex-[1_1_100%] truncate font-mono text-[13px] sm:flex-1">{{ i.email }}</span>
              <span class="rounded-full bg-secondary px-2.5 py-1 text-xs font-semibold text-secondary-foreground">{{ roles[i.role].label }}</span>
              <span class="text-[13px]" :class="i.status === 'expired' ? 'font-semibold text-warning-foreground' : 'text-muted-foreground'">
                {{ i.status === 'expired' ? 'Expired' : `Expires ${date(i.expires_at)}` }}
              </span>
              <Button variant="ghost" size="sm" @click="resend(i)"><RotateCw />Resend</Button>
              <Button variant="ghost" size="sm" class="text-destructive" @click="revoke(i)"><X />Withdraw</Button>
            </li>
          </ul>
        </section>
      </div>

      <form v-if="canManage" class="flex w-full flex-[1_1_320px] flex-col gap-3.5 rounded-[22px] border bg-card p-5 lg:max-w-[380px]" novalidate @submit.prevent="sendInvite">
        <SectionHeader title="Invite someone" hint="They get an email with a link to join.">
          <span class="rounded-full bg-secondary px-3 py-1.5 text-[13px] font-semibold whitespace-nowrap text-secondary-foreground">✓ {{ roles[invite.role].label }}</span>
        </SectionHeader>
        <FormField id="invite-email" label="Email" :error="inviteErrors.email">
          <Input id="invite-email" v-model="invite.email" type="email" placeholder="name@company.com" :aria-invalid="!!inviteErrors.email" class="h-10" />
        </FormField>
        <div role="radiogroup" aria-label="Role" class="flex flex-col gap-2">
          <span class="text-sm font-semibold">Role</span>
          <button
            v-for="r in assignableRoles"
            :key="r"
            type="button"
            role="radio"
            :aria-checked="invite.role === r"
            class="flex items-start gap-3 rounded-xl border p-3 text-left transition-colors"
            :class="invite.role === r ? 'border-primary bg-accent ring-1 ring-primary' : 'hover:bg-muted'"
            @click="invite.role = r"
          >
            <span class="mt-0.5 size-4 shrink-0 rounded-full border-2" :class="invite.role === r ? 'border-[5px] border-primary' : 'border-muted-foreground/50'" aria-hidden="true" />
            <span><span class="block text-sm font-semibold">{{ roles[r].label }}</span><span class="block text-[13px] text-muted-foreground">{{ roles[r].can }}</span></span>
          </button>
          <p v-if="inviteErrors.role" class="text-sm font-medium text-destructive">{{ inviteErrors.role }}</p>
        </div>
        <Button type="submit" class="h-10" :disabled="inviting || !invite.email">{{ inviting ? 'Sending…' : 'Send invitation' }}</Button>
        <p class="text-xs text-muted-foreground">Only the owner can hand over ownership or delete the organization.</p>
      </form>
    </div>

    <MemberProjectsDialog v-if="scoping" v-model:open="scopeOpen" :org="org.id" :name="scoping.user.name" :all-projects="scoping.all_projects" :project-ids="scoping.project_ids" :busy="savingScope" @save="saveScope" />
    <ConfirmDialog v-model:open="confirm.open" :title="confirm.title" :description="confirm.description" :confirm="confirm.label" :destructive="confirm.destructive" @confirmed="confirm.action()" />
  </div>
</template>
