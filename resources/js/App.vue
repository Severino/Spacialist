<template>
    <div class="d-flex flex-column h-100">
        <div
            v-if="state.init"
            class="d-flex flex-column h-100"
        >
            <router-view />
        </div>
        <modals-container />
        <div
            id="toast-container"
            class="toast-container ps-3 pb-3"
        />
    </div>
</template>

<script>
    import {
        reactive,
        onMounted,
        watch,
    } from 'vue';
    import {
        useRoute,
        useRouter,
    } from 'vue-router';

    import {
        ModalsContainer,
    } from 'vue-final-modal';

    import useSystemStore from '@/bootstrap/stores/system.js';
    import useUserStore from './bootstrap/stores/user.js';

    import { useI18n } from 'vue-i18n';
    import { provideToast, useToast } from '@/plugins/toast.js';

    import {
        throwError,
    } from '@/helpers/helpers.js';

    export default {
        components: {
            'modals-container': ModalsContainer,
        },
        setup(props) {
            const { t } = useI18n();
            const systemStore = useSystemStore();
            const userStore = useUserStore();
            const route = useRoute();
            const router = useRouter();

            // FETCH

            const state = reactive({
                init: false,
                // init: computed(_ => systemStore.appInitialized),
            });

            watch(() => userStore.userLoggedIn, (loggedIn) => {
                if(!loggedIn) {
                    if(route.name !== 'login') {
                        router.replace({
                            name: 'login',
                            query: route.fullPath == '/' ? {} : {
                                redirectTo: route.fullPath,
                            },
                        });
                    }
                } else if(route.name == 'login') {
                    router.replace(route.query.redirectTo || { name: 'home' });
                }
            });

            // ON MOUNTED
            onMounted(async _ => {
                provideToast({
                    duration: 2500,
                    autohide: true,
                    channel: 'success',
                    icon: true,
                    simple: false,
                    is_tag: false,
                    container: 'toast-container',
                });
                useToast();

                try {
                    await userStore.checkAuth();
                } catch(e) {
                    if(e.response.status == 401) {
                        systemStore.setAppState(true);
                    } else {
                        throwError(e);
                    }
                }
                state.init = true;
            });

            // RETURN
            return {
                t,
                // HELPERS
                // LOCAL
                // PROPS
                // STATE
                state,
            };
        }
    };
</script>
