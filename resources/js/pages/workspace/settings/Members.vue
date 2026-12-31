<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { Form, Head, router, useForm } from '@inertiajs/vue3';
import {
    SolarMail as Mail,
    SolarShieldCheck as ShieldCheck,
    SolarUserPlus as UserPlus,
    SolarUsers as Users,
    SolarPencil as Pencil,
    SolarTrash2 as Trash2,
} from '@/lib/solarIcons';
import { computed, reactive, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { SelectMenu } from '@/components/ui/select';
import type { SelectMenuGroup, SelectMenuOption } from '@/components/ui/select';
import { getInitials } from '@/composables/useInitials';
import { onWorkspace } from '@/lib/workspaceRoute';
import invitationRoutes from '@/routes/workspace/invitations';
import joinRequestRoutes from '@/routes/workspace/join-requests';
import memberRoutes from '@/routes/workspace/members';
import roleRoutes from '@/routes/workspace/roles';
import type {
    Workspace,
    WorkspaceInvitation,
    WorkspaceMember,
    WorkspaceRoleKey,
    WorkspaceRoleOption,
} from '@/types';
import AppButton from '@/components/workspace/AppButton.vue';
import ExtensionSlot from '@/components/ExtensionSlot.vue';
import type { Component } from 'vue';
import PickerMenu from '@/components/workspace/PickerMenu.vue';
import type { PickerOption } from '@/components/workspace/PickerMenu.vue';
import ScimProvisioning from '@/components/workspace/ScimProvisioning.vue';
import type { ScimSettings } from '@/components/workspace/ScimProvisioning.vue';
import SubmitButton from '@/components/workspace/SubmitButton.vue';
import ServiceAccountsTile from '@/components/workspace/ServiceAccountsTile.vue';
import type { ServiceAccount } from '@/components/workspace/ServiceAccountsTile.vue';
import Tile from '@/components/workspace/Tile.vue';

const slotParts = import.meta.glob<Component>(
    '../../../../../vendor/serveroshq/*/resources/js/slots/workspace/settings/Members/**/*.vue',
    { eager: true, import: 'default' },
);

type CustomRole = {
    id: number;
    name: string;
    description: string | null;
    permissions: string[];
};

type Props = {
    workspace: Workspace;
    members: (WorkspaceMember & {
        customRoleId: number | null;
        twoFactor: boolean;
        scim?: boolean;
    })[];
    invitations: (WorkspaceInvitation & { customRoleId: number | null })[];
    roles: WorkspaceRoleOption[];
    canManageMembers: boolean;
    serviceAccounts: ServiceAccount[];
    hasStaffRoles: boolean;
    hasCustomRoles: boolean;
    customRoles: CustomRole[];
    permissions: { value: string; label: string }[];
    requireTwoFactor: boolean;
    joinRequests: JoinRequest[];
    joinRole: string;
    scim?: ScimSettings | null;
};

type JoinRequest = {
    id: number;
    name: string;
    email: string;
    avatar: string | null;
    domain: string | null;
    askedAt: string | null;
};

defineOptions({ inheritAttrs: false });

const props = defineProps<Props>();

const slug = computed(() => props.workspace.slug);

const assignableRoles = computed(() =>
    props.roles.filter((role) => role.value !== 'owner'),
);

function roleLabel(
    role: WorkspaceRoleKey,
    customRoleId?: number | null,
): string {
    const custom = props.customRoles.find((item) => item.id === customRoleId);
    if (custom) return custom.name;
    return props.roles.find((option) => option.value === role)?.label ?? role;
}

function roleValue(
    role: WorkspaceRoleKey,
    customRoleId: number | null,
): string {
    return customRoleId ? `custom:${customRoleId}` : role;
}

const editing = ref<CustomRole | null>(null);
const roleForm = useForm({
    name: '',
    description: '',
    permissions: [] as string[],
});
const showRoleForm = ref(false);

function startRole(role: CustomRole | null): void {
    editing.value = role;
    roleForm.clearErrors();
    roleForm.name = role?.name ?? '';
    roleForm.description = role?.description ?? '';
    roleForm.permissions = [...(role?.permissions ?? [])];
    showRoleForm.value = true;
}

function saveRole(): void {
    const options = {
        preserveScroll: true,
        onSuccess: () => {
            showRoleForm.value = false;
        },
    };
    if (editing.value) {
        const route = roleRoutes.update({
            workspace: slug.value,
            role: editing.value.id,
        });
        roleForm.put(onWorkspace(route).url, options);
    } else {
        roleForm.post(onWorkspace(roleRoutes.store(slug.value)).url, options);
    }
}

function deleteRole(role: CustomRole): void {
    if (
        !window.confirm(
            trans('Delete the :name role? Its members become Viewers.', {
                name: String(role.name),
            }),
        )
    )
        return;
    const route = roleRoutes.destroy({ workspace: slug.value, role: role.id });
    router.delete(onWorkspace(route).url, {
        preserveScroll: true,
    });
}

function permissionLabel(value: string): string {
    return props.permissions.find((p) => p.value === value)?.label ?? value;
}

function isRoleAvailable(role: WorkspaceRoleOption): boolean {
    return !role.staff || props.hasStaffRoles;
}

function canEdit(member: WorkspaceMember): boolean {
    return props.canManageMembers && member.role !== 'owner' && !member.isYou;
}

function customRoleGroup(): SelectMenuGroup<string>[] {
    return props.hasCustomRoles && props.customRoles.length
        ? [
              {
                  label: trans('Your roles'),
                  options: props.customRoles.map((role) => ({
                      value: `custom:${role.id}`,
                      label: role.name,
                  })),
              },
          ]
        : [];
}

const inviteRole = ref<string>(props.hasStaffRoles ? 'member' : 'admin');
const inviteRoleOptions = computed(
    (): (SelectMenuOption<string> | SelectMenuGroup<string>)[] => [
        ...assignableRoles.value.map((role) => ({
            value: role.value as string,
            label: role.label + (isRoleAvailable(role) ? '' : ' (Pro)'),
            disabled: !isRoleAvailable(role),
        })),
        ...customRoleGroup(),
    ],
);

function memberRoleOptions(
    member: WorkspaceMember,
): (SelectMenuOption<string> | SelectMenuGroup<string>)[] {
    return [
        ...assignableRoles.value.map((role) => ({
            value: role.value as string,
            label: role.label,
            disabled: !isRoleAvailable(role) && role.value !== member.role,
        })),
        ...customRoleGroup(),
    ];
}

function changeRole(member: WorkspaceMember, role: string): void {
    router.patch(
        onWorkspace(
            memberRoutes.update({ workspace: slug.value, member: member.id }),
        ).url,
        { role },
        { preserveScroll: true },
    );
}

function removeMember(member: WorkspaceMember & { scim?: boolean }): void {
    const message = member.isYou
        ? trans("Leave :name? You'll need a new invite to come back.", {
              name: String(props.workspace.name),
          })
        : member.scim
          ? trans(
                'Remove :nameValue from :name2? Your identity provider manages them, so its next sync may add them back. To keep them out, remove them there.',
                {
                    nameValue: String(member.name),
                    name2: String(props.workspace.name),
                },
            )
          : trans('Remove :nameValue from :name2?', {
                nameValue: String(member.name),
                name2: String(props.workspace.name),
            });

    if (!window.confirm(message)) {
        return;
    }

    router.delete(
        onWorkspace(
            memberRoutes.destroy({ workspace: slug.value, member: member.id }),
        ).url,
        { preserveScroll: true },
    );
}

function revoke(invitation: WorkspaceInvitation): void {
    router.delete(
        onWorkspace(
            invitationRoutes.destroy({
                workspace: slug.value,
                invitation: invitation.id,
            }),
        ).url,
        { preserveScroll: true },
    );
}

const joinRoleOptions = computed<PickerOption<string>[]>(() => [
    ...assignableRoles.value
        .filter((role) => isRoleAvailable(role))
        .map((role) => ({ value: role.value, label: role.label })),
    ...(props.hasCustomRoles
        ? props.customRoles.map((role) => ({
              value: `custom:${role.id}`,
              label: role.name,
          }))
        : []),
]);
const requestRoles = reactive<Record<number, string>>({});
function requestRole(request: JoinRequest): string {
    const fallback = joinRoleOptions.value.some(
        (option) => option.value === props.joinRole,
    )
        ? props.joinRole
        : (joinRoleOptions.value[0]?.value ?? 'admin');
    return requestRoles[request.id] ?? fallback;
}

const deciding = ref<number | null>(null);
function decide(request: JoinRequest, approve: boolean): void {
    deciding.value = request.id;
    const args = { workspace: slug.value, joinRequest: request.id };
    router.post(
        onWorkspace(
            approve
                ? joinRequestRoutes.approve(args)
                : joinRequestRoutes.deny(args),
        ).url,
        approve ? { role: requestRole(request) } : {},
        {
            preserveScroll: true,
            onFinish: () => (deciding.value = null),
        },
    );
}

const inviteRoute = computed(() =>
    onWorkspace(invitationRoutes.store(slug.value)),
);

const dateFormat = new Intl.DateTimeFormat('en-GB', {
    day: 'numeric',
    month: 'short',
});

function formatDate(value: string | null): string {
    return value ? dateFormat.format(new Date(value)) : '';
}

const selectClass =
    'h-8 rounded-md border border-input bg-transparent pr-2.5 pl-3 text-[13px]/4 text-(--ds-text) shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed dark:bg-input/30';
</script>

<template>
    <Head :title="$t('Members')" />

    <div class="flex flex-col">
        <Tile
            id="invite"
            v-if="canManageMembers"
            :title="$t('Invite people')"
            :description="
                $t(
                    'They\'ll get an email with a link to join. Links expire after 7 days.',
                )
            "
            :icon="UserPlus"
        >
            <Form
                :action="inviteRoute.url"
                method="post"
                :reset-on-success="['email']"
                :options="{ preserveScroll: true }"
                v-slot="{ errors, processing, recentlySuccessful }"
                class="flex flex-col gap-2"
            >
                <div class="flex flex-wrap items-end gap-2">
                    <div class="grid min-w-56 grow gap-2">
                        <Label
                            for="invite-email"
                            class="text-[13px]/5 font-medium text-(--ds-text-muted)"
                            >{{ $t('Email address') }}</Label
                        >
                        <Input
                            id="invite-email"
                            type="email"
                            name="email"
                            required
                            :placeholder="$t('sam@company.com')"
                        />
                    </div>
                    <div class="grid gap-2">
                        <Label
                            for="invite-role"
                            class="text-[13px]/5 font-medium text-(--ds-text-muted)"
                            >{{ $t('Role') }}</Label
                        >
                        <SelectMenu
                            id="invite-role"
                            v-model="inviteRole"
                            name="role"
                            :options="inviteRoleOptions"
                            :class="[selectClass, 'h-9 min-w-32']"
                        />
                    </div>
                    <SubmitButton
                        :label="$t('Send invite')"
                        busy-label="Sending…"
                        done-label="Sent"
                        size="md"
                        class="h-9"
                        :processing="processing"
                        :done="recentlySuccessful"
                    />
                </div>
                <InputError :message="errors.email" />
                <InputError :message="errors.role" />
            </Form>
        </Tile>

        <Tile id="members" :title="$t('Members')" :icon="Users" :padded="false">
            <template #actions>
                <span
                    class="rounded-md bg-(--ds-hover) px-1.75 py-px text-xs/4.5 font-medium text-(--ds-text-secondary) tabular-nums"
                >
                    {{ members.length }}
                </span>
            </template>

            <ul class="ds-tile-rows">
                <li
                    v-for="member in members"
                    :key="member.id"
                    class="ds-tile-row flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3"
                >
                    <Avatar class="size-8 shrink-0 rounded-full">
                        <AvatarImage
                            v-if="member.avatar"
                            :src="member.avatar"
                            :alt="member.name"
                        />
                        <AvatarFallback
                            class="rounded-full bg-(--ds-hover) text-xs text-(--ds-text-secondary)"
                        >
                            {{ getInitials(member.name) }}
                        </AvatarFallback>
                    </Avatar>
                    <div class="flex min-w-0 grow flex-col">
                        <span class="truncate text-[13px]/5 font-medium">
                            {{ member.name }}
                            <span
                                v-if="member.isYou"
                                class="font-normal text-(--ds-text-muted)"
                            >
                                {{ ' ' + $t('(you)') + ' ' }}
                            </span>
                        </span>
                        <span class="truncate text-xs/4 text-(--ds-text-muted)">
                            {{ member.email }}
                            <span
                                v-if="requireTwoFactor && !member.twoFactor"
                                class="ml-1 text-(--ds-amber)"
                                >{{ $t('· needs two-factor') }}</span
                            >
                        </span>
                    </div>

                    <span
                        v-if="member.scim"
                        class="rounded-full border border-(--ds-border) px-1.75 py-px text-[11.5px]/4 text-(--ds-text-muted)"
                        :title="
                            $t(
                                'Added by your identity provider. Its next sync can change a role you set here.',
                            )
                        "
                    >
                        {{ $t('Managed by SCIM') }}
                    </span>

                    <SelectMenu
                        v-if="canEdit(member)"
                        :model-value="
                            roleValue(member.role, member.customRoleId)
                        "
                        :options="memberRoleOptions(member)"
                        :class="selectClass"
                        :aria-label="
                            $t('Role for :name', { name: String(member.name) })
                        "
                        @change="(role) => changeRole(member, role)"
                    />
                    <span
                        v-else
                        class="rounded-md bg-(--ds-hover) px-1.75 py-px text-xs/4.5 font-medium text-(--ds-text-secondary)"
                    >
                        {{ roleLabel(member.role, member.customRoleId) }}
                    </span>

                    <AppButton
                        v-if="
                            member.role !== 'owner' &&
                            (member.isYou || canManageMembers)
                        "
                        variant="danger"
                        size="sm"
                        @click="removeMember(member)"
                    >
                        {{ member.isYou ? $t('Leave') : $t('Remove') }}
                    </AppButton>
                </li>
            </ul>
            <div
                v-if="$page.props.errors.member || $page.props.errors.role"
                class="px-5 pb-3"
            >
                <InputError :message="$page.props.errors.member" />
                <InputError :message="$page.props.errors.role" />
            </div>
        </Tile>

        <ServiceAccountsTile
            :workspace-slug="workspace.slug"
            :accounts="serviceAccounts"
            :roles="assignableRoles"
            :can-manage="canManageMembers"
        />

        <Tile
            id="join-requests"
            v-if="canManageMembers && joinRequests.length"
            :title="$t('Waiting to join')"
            :description="
                $t(
                    'They signed in with Google on one of your domains and asked to join.',
                )
            "
            :icon="UserPlus"
            :padded="false"
        >
            <ul class="ds-tile-rows">
                <li
                    v-for="request in joinRequests"
                    :key="request.id"
                    class="ds-tile-row flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3"
                >
                    <Avatar class="size-8 shrink-0 rounded-full">
                        <AvatarImage
                            v-if="request.avatar"
                            :src="request.avatar"
                            :alt="request.name"
                        />
                        <AvatarFallback
                            class="rounded-full bg-(--ds-hover) text-xs text-(--ds-text-secondary)"
                        >
                            {{ getInitials(request.name) }}
                        </AvatarFallback>
                    </Avatar>
                    <div class="flex min-w-0 grow flex-col">
                        <span class="truncate text-[13px]/5 font-medium">
                            {{ request.name }}
                        </span>
                        <span class="truncate text-xs/4 text-(--ds-text-muted)">
                            {{ request.email }}
                            <template v-if="request.askedAt">
                                {{
                                    ' ' +
                                    $t('· asked :date', {
                                        date: formatDate(request.askedAt),
                                    })
                                }}
                            </template>
                        </span>
                    </div>
                    <div class="w-36">
                        <PickerMenu
                            :id="`join-request-role-${request.id}`"
                            :model-value="requestRole(request)"
                            :options="joinRoleOptions"
                            @update:model-value="
                                (value: string) =>
                                    (requestRoles[request.id] = value)
                            "
                        />
                    </div>
                    <div class="flex gap-1.5">
                        <AppButton
                            variant="primary"
                            size="sm"
                            :disabled="deciding === request.id"
                            @click="decide(request, true)"
                        >
                            {{ $t('Let in') }}
                        </AppButton>
                        <AppButton
                            variant="quiet"
                            size="sm"
                            :disabled="deciding === request.id"
                            @click="decide(request, false)"
                        >
                            {{ $t('Turn down') }}
                        </AppButton>
                    </div>
                </li>
            </ul>
        </Tile>

        <Tile
            id="invites"
            v-if="invitations.length"
            :title="$t('Pending invites')"
            :icon="Mail"
            :padded="false"
        >
            <ul class="ds-tile-rows">
                <li
                    v-for="invitation in invitations"
                    :key="invitation.id"
                    class="ds-tile-row flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3"
                >
                    <div class="flex min-w-0 grow flex-col">
                        <span class="truncate text-[13px]/5 font-medium">
                            {{ invitation.email }}
                        </span>
                        <span class="text-xs/4 text-(--ds-text-muted)">
                            {{
                                roleLabel(
                                    invitation.role,
                                    invitation.customRoleId,
                                )
                            }}
                            <template v-if="invitation.invitedBy">
                                {{
                                    ' ' +
                                    $t('· invited by :invitedBy', {
                                        invitedBy: invitation.invitedBy,
                                    })
                                }}
                            </template>
                            ·
                            <span
                                :class="{
                                    'text-(--ds-amber)': invitation.expired,
                                }"
                            >
                                {{
                                    invitation.expired
                                        ? 'expired'
                                        : `expires ${formatDate(invitation.expiresAt)}`
                                }}
                            </span>
                        </span>
                    </div>
                    <AppButton
                        v-if="canManageMembers"
                        variant="quiet"
                        size="sm"
                        @click="revoke(invitation)"
                    >
                        {{ ' ' + $t('Revoke') + ' ' }}
                    </AppButton>
                </li>
            </ul>
        </Tile>

        <ScimProvisioning
            v-if="scim"
            :workspace-name="workspace.name"
            :scim="scim"
            :role-options="joinRoleOptions"
        />

        <ExtensionSlot
            :parts="slotParts"
            name="workspace/settings/Members/after-invitations"
            :workspace-name="workspace.name"
            :role-options="joinRoleOptions"
        />

        <Tile
            id="roles"
            :title="$t('Roles')"
            :icon="ShieldCheck"
            guide="/guides/members-and-roles#roles"
            :guide-label="$t('What can each role do?')"
        >
            <dl class="grid gap-3 sm:grid-cols-2">
                <div
                    v-for="role in roles"
                    :key="role.value"
                    class="ds-tile-inner px-4 py-3"
                >
                    <dt
                        class="flex items-center gap-2 text-[13px]/5 font-medium"
                    >
                        {{ role.label }}
                    </dt>
                    <dd class="text-[13px]/5 text-(--ds-text-muted)">
                        {{ role.description }}
                    </dd>
                </div>
            </dl>

            <div
                class="mt-5 flex flex-col gap-3 border-t border-(--ds-divider) pt-5"
            >
                <div class="flex items-center justify-between gap-3">
                    <div class="flex flex-col">
                        <span
                            class="flex items-center gap-2 text-[13px]/5 font-medium"
                        >
                            {{ ' ' + $t('Your roles') }}
                        </span>
                        <span class="text-[13px]/5 text-(--ds-text-muted)">
                            {{ $t('Pick exactly what a role can do.') }}
                        </span>
                    </div>
                    <AppButton
                        v-if="
                            hasCustomRoles && canManageMembers && !showRoleForm
                        "
                        size="sm"
                        @click="startRole(null)"
                    >
                        {{ ' ' + $t('Add role') + ' ' }}
                    </AppButton>
                </div>

                <form
                    v-if="showRoleForm"
                    class="ds-tile-inner flex flex-col gap-4 p-4"
                    @submit.prevent="saveRole"
                >
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div class="grid gap-2">
                            <Label
                                for="role-name"
                                class="text-[13px]/5 font-medium text-(--ds-text-muted)"
                                >{{ $t('Name') }}</Label
                            >
                            <Input
                                id="role-name"
                                v-model="roleForm.name"
                                :placeholder="$t('Billing manager')"
                                required
                            />
                            <InputError :message="roleForm.errors.name" />
                        </div>
                        <div class="grid gap-2">
                            <Label
                                for="role-description"
                                class="text-[13px]/5 font-medium text-(--ds-text-muted)"
                                >{{ $t('Description') }}</Label
                            >
                            <Input
                                id="role-description"
                                v-model="roleForm.description"
                                :placeholder="$t('Optional')"
                            />
                        </div>
                    </div>
                    <fieldset class="flex flex-col gap-2">
                        <legend
                            class="mb-1 text-[13px]/5 font-medium text-(--ds-text-muted)"
                        >
                            {{
                                ' ' +
                                $t('Can do (everyone can view the workspace)') +
                                ' '
                            }}
                        </legend>
                        <label
                            v-for="permission in permissions"
                            :key="permission.value"
                            class="flex cursor-pointer items-center gap-2.5 text-[13px]/5"
                        >
                            <input
                                v-model="roleForm.permissions"
                                type="checkbox"
                                :value="permission.value"
                                class="size-4 accent-[#3B7BFF]"
                            />
                            {{ permission.label }}
                        </label>
                        <InputError :message="roleForm.errors.permissions" />
                    </fieldset>
                    <div class="flex justify-end gap-2">
                        <AppButton
                            variant="quiet"
                            size="sm"
                            type="button"
                            @click="showRoleForm = false"
                        >
                            {{ ' ' + $t('Cancel') + ' ' }}
                        </AppButton>
                        <AppButton
                            variant="primary"
                            size="sm"
                            type="submit"
                            :disabled="roleForm.processing"
                        >
                            {{ editing ? $t('Save role') : $t('Add role') }}
                        </AppButton>
                    </div>
                </form>

                <ul v-if="customRoles.length" class="grid gap-3 sm:grid-cols-2">
                    <li
                        v-for="role in customRoles"
                        :key="role.id"
                        class="ds-tile-inner flex flex-col gap-1.5 px-4 py-3"
                        :class="{ 'opacity-60': !hasCustomRoles }"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-[13px]/5 font-medium">{{
                                role.name
                            }}</span>
                            <span
                                v-if="hasCustomRoles && canManageMembers"
                                class="flex gap-1"
                            >
                                <button
                                    type="button"
                                    class="cursor-pointer rounded-md p-1 text-(--ds-text-muted) hover:bg-(--ds-hover) hover:text-(--ds-text)"
                                    :aria-label="
                                        $t('Edit :name', {
                                            name: String(role.name),
                                        })
                                    "
                                    @click="startRole(role)"
                                >
                                    <Pencil class="size-3.5" />
                                </button>
                                <button
                                    type="button"
                                    class="cursor-pointer rounded-md p-1 text-(--ds-text-muted) hover:bg-(--ds-red)/10 hover:text-(--ds-red)"
                                    :aria-label="
                                        $t('Delete :name', {
                                            name: String(role.name),
                                        })
                                    "
                                    @click="deleteRole(role)"
                                >
                                    <Trash2 class="size-3.5" />
                                </button>
                            </span>
                        </div>
                        <span
                            v-if="role.description"
                            class="text-[13px]/5 text-(--ds-text-muted)"
                        >
                            {{ role.description }}
                        </span>
                        <span class="text-xs/4 text-(--ds-text-secondary)">
                            {{
                                role.permissions.length
                                    ? role.permissions
                                          .map(permissionLabel)
                                          .join(' · ')
                                    : $t('View only')
                            }}
                        </span>
                    </li>
                </ul>
            </div>
        </Tile>
    </div>
</template>
