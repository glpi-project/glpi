<script setup>
    /* global hotkeys, fuzzy */
    import {computed, ref, watch} from "vue";

    let shortcut = `<kbd>Ctrl</kbd> + <kbd>Alt</kbd> + <kbd>G</kbd>`;
    if (navigator.userAgent.includes('Mac')) {
        shortcut = `<kbd>⌥ (option)</kbd> + <kbd>⌘ (command)</kbd> + <kbd>G</kbd>`;
    }
    const shortcut_message = __("Tip: You can call this modal with %s keys combination").replace('%s', shortcut);
    const header_message = __('Go to menu');
    const placeholder = __("Start typing to find a menu");

    const input_text = ref(null);
    const all_menus = ref([]);

    // Highlight markers are inserted in the raw title and replaced by HTML tags after escaping,
    // to prevent them from being inserted inside an HTML entity (e.g. `&<b>g</b>t;`)
    const highlight_pre = '\u0002';
    const highlight_post = '\u0003';
    const results = computed(() => {
        return fuzzy.filter(input_text.value, all_menus.value, {
            pre: highlight_pre,
            post: highlight_post,
            extract: (el) => {
                return el.title;
            }
        }).map((result) => {
            result.string = _.escape(result.string)
                .replaceAll(highlight_pre, '<b>')
                .replaceAll(highlight_post, '</b>');
            return result;
        });
    });
    // Allow using arrow keys to navigate results and make the li active
    const active_result = ref(0);
    const navigate_results = (e) => {
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            if (active_result.value < results.value.length - 1) {
                active_result.value++;
            }
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            if (active_result.value > 0) {
                active_result.value--;
            }
        } else if (e.key === 'Enter') {
            e.preventDefault();
            if (results.value[active_result.value]) {
                window.location.href = results.value[active_result.value].original.url;
            } else if (results.value.length > 0) {
                window.location.href = results.value[0].original.url;
            }
        }
    };
    watch(input_text, () => {
        active_result.value = 0;
    });
    watch(active_result, () => {
        const results = $('#fuzzysearch .results');
        const active_li = results.find('li.active');
        const new_active_li = results.find(`li:nth-child(${active_result.value + 1})`);
        if (new_active_li) {
            if (active_li) {
                active_li.removeClass('active');
            }
            new_active_li.addClass('active');
            results.scrollTop(new_active_li.position().top - results.find('li:first-child').position().top);
        }
    });

    const trigger_fuzzy = () => {
        if (all_menus.value.length === 0) {
            $.ajax({
                url: CFG_GLPI.root_doc + '/ajax/fuzzysearch.php',
                method: 'GET',
                dataType: 'json'
            }).then((response) => {
                all_menus.value = response;
            });
        }
        const fuzzy_search = $('#fuzzysearch');
        if (!fuzzy_search.parent().is('body')) {
            fuzzy_search.detach().appendTo('body');
        }
        fuzzy_search.modal('show');
        input_text.value = '';
        $('#fuzzysearch input').focus();
    };
    const hideModal = () => {
        $('#fuzzysearch').modal('hide');
    };

    // eslint-disable-next-line vue/no-setup-props-destructure
    $(document).on('click', '.trigger-fuzzy', trigger_fuzzy);
    $(document).on('keydown', (e) => {
        // On macOS, Option alters the produced character, so rely on the physical key there.
        if (e.key === 'g' || (e.metaKey && e.code === 'KeyG')) {
            if ((e.ctrlKey || e.metaKey) && e.altKey) {
                e.preventDefault();
                trigger_fuzzy();
            }
        }
    });
</script>

<template>
    <div id="fuzzysearch" class="modal" tabindex="-1" @keydown.esc="hideModal" @keyup="navigate_results">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">
                        <i class="ti ti-arrow-big-right me-2"></i>
                        {{ header_message }}
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-info d-flex" role="alert">
                        <i class="ti ti-alert-circle-filled fa-2x me-2"></i>
                        <p v-html="shortcut_message"></p>
                    </div>
                    <div role="search">
                        <input type="text" class="form-control" name="fuzzysearch_modal_search_menu" :placeholder="placeholder" v-model="input_text">
                    </div>
                    <ul class="results list-group mt-2">
                        <li v-for="result in results" :key="result.index" class="list-group-item">
                            <a :href="result.original.url" v-html="result.string"></a>
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>

</style>
