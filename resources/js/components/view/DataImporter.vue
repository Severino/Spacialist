<template>
    <div class="data-importer h-100 d-flex flex-column overflow-hidden">
        <header>
            <h4>{{ t(`main.importer.title`) }}</h4>
        </header>
        <div
            class="layout flex-grow-1 overflow-hidden"
            :class="state.csvTableCollapsed ? 'extended' : 'limited'"
        >
            <div class="controls">
                <div class="card overflow-y-auto">
                    <header :class="cardHeaderClasses">
                        {{ t('main.importer.entity_settings') }}
                        <div class="toolbox" />
                    </header>
                    <div class="card-body overflow-y-auto mh-100">
                        <EntityImporterSettings
                            v-if="state.fileLoaded"
                            v-model:entityType="entitySettings.entityType"
                            v-model:entityName="entitySettings.entityName"
                            v-model:entity-parent="entitySettings.entityParent"
                            :stats="state.stats"
                            :available-entity-types="availableEntityTypes"
                            :available-columns="state.availableColumns"
                            :disabled="state.inputsDissabled"
                            @update:entity-name="onNameColumnChanged"
                            @update:entity-parent="onParentColumnChanged"
                        />
                        <Alert
                            v-else
                            :message="t('main.importer.info.entity_settings_require_file')"
                            type="info"
                        />
                    </div>
                </div>
                <div class="card overflow-y-auto">
                    <header :class="cardHeaderClasses">
                        <span>
                            {{ t('main.importer.attribute_mapping') }}
                            <span
                                v-if="state.fileLoaded && mappingCount.total > 0"
                                class="badge ms-1"
                                :class="mappingCount.missing > 0 ? 'text-bg-warning' : 'text-bg-success'"
                                :title="t('main.importer.mapping.missing', { cnt: mappingCount.missing }, mappingCount.missing)"
                            >
                                {{ mappingCount.mapped }} / {{ mappingCount.total }}
                            </span>
                            <span
                                v-if="state.fileLoaded && mappingCount.missing > 0"
                                class="small text-body-secondary ms-1"
                            >
                                {{ t('main.importer.mapping.missing', { cnt: mappingCount.missing }, mappingCount.missing) }}
                            </span>
                        </span>
                        <div class="toolbox btn-group">
                            <button
                                type="button"
                                class="btn btn-sm btn-outline-primary"
                                :disabled="!canEditMapping"
                                :title="t('main.importer.mapping.guess_info')"
                                @click="guessAttributeMapping()"
                            >
                                <i class="fas fa-fw fa-magic" />
                                {{ t('main.importer.mapping.guess') }}
                            </button>
                            <button
                                type="button"
                                class="btn btn-sm btn-outline-danger"
                                :disabled="!canEditMapping || mappingCount.mapped == 0"
                                @click="clearAttributeMapping()"
                            >
                                <i class="fas fa-fw fa-times" />
                                {{ t('global.clear') }}
                            </button>
                        </div>
                    </header>
                    <div class="card-body overflow-y-auto mh-100">
                        <EntityAttributeMapping
                            v-if="state.fileLoaded && !!entitySettings.entityType"
                            v-model:attribute-mapping="attributeSettings.mapping"
                            :available-columns="state.availableColumns"
                            :available-attributes="state.availableAttributes"
                            :stats="state.stats"
                            :disabled="state.inputsDissabled"
                            @row-changed="onAttributeMappingSelected"
                        />
                        <Alert
                            v-else
                            type="info"
                            :message="t('main.importer.info.entity_type_has_no_attributes')"
                        />
                    </div>
                </div>
                <div class="card overflow-y-auto">
                    <header :class="cardHeaderClasses">
                        {{ t('main.importer.import_settings') }}
                    </header>
                    <div class="card-body overflow-y-auto mh-100">
                        <div
                            v-if="state.progress.phase"
                            class="mb-3"
                        >
                            <div class="d-flex justify-content-between small mb-1">
                                <span>
                                    {{ t(`main.importer.progress.${state.progress.phase}`) }}
                                    <span v-if="state.progress.rows > 0">
                                        &middot; {{ t('main.importer.progress.rows', { cnt: state.progress.rows.toLocaleString() }, state.progress.rows) }}
                                    </span>
                                </span>
                                <span class="font-monospace">
                                    <i class="fas fa-fw fa-stopwatch" />
                                    {{ formatDuration(state.progress.elapsedMs) }}
                                </span>
                            </div>
                            <div
                                class="progress"
                                role="progressbar"
                                :aria-valuenow="state.progress.percent"
                                aria-valuemin="0"
                                aria-valuemax="100"
                            >
                                <div
                                    class="progress-bar"
                                    :class="{
                                        'progress-bar-striped progress-bar-animated': state.uploading,
                                        'bg-success': state.progress.phase == 'done',
                                        'bg-danger': state.progress.phase == 'failed',
                                    }"
                                    :style="{ width: `${state.progress.percent}%` }"
                                >
                                    {{ state.progress.percent }}%
                                </div>
                            </div>
                        </div>
                        <importer-update-state
                            v-if="state.validated"
                            :conflict="state.validationData.conflict"
                            :update="state.validationData.update"
                            :create="state.validationData.create"
                            :imported="state.imported"
                            :errors="state.validationErrors"
                        />
                        <Alert
                            v-else
                            :message="t('main.importer.validation.waiting')"
                            type="info"
                        />
                    </div>

                    <footer class="card-footer d-flex flex-wrap align-items-center justify-content-between gap-2">
                        <div class="d-flex btn-group">
                            <button
                                type="button"
                                class="btn btn-sm btn-outline-danger"
                                :disabled="!state.fileLoaded"
                                @click="removeFile()"
                            >
                                {{ t('global.remove_file') }}
                            </button>
                            <button
                                class="btn btn-sm btn-outline-danger"
                                :disabled="!state.fileLoaded"
                                @click="cancelImport"
                            >
                                {{ t(`global.reset`) }}
                            </button>
                        </div>
                        <LoadingButton
                            v-if="!state.validated"
                            :loading="state.validating"
                            class="btn btn-sm btn-outline-primary"
                            :disabled="!canValidate || state.validating"
                            @click="validate"
                        >
                            <template #icon>
                                <i class="fas fa-check me-1" />
                            </template>
                            {{ t(`main.importer.validate`) }}
                        </LoadingButton>
                        <div
                            v-else
                            class="btn-group"
                        >
                            <button
                                class="btn btn-sm btn-outline-primary"
                                @click="resetValidation"
                            >
                                {{ t(`global.edit`) }}
                            </button>
                            <LoadingButton
                                :loading="state.uploading"
                                class="btn btn-sm btn-outline-primary"
                                :disabled="!canImport || state.uploading"
                                @click="upload"
                            >
                                {{ t(`main.importer.import_btn`) }}
                            </LoadingButton>
                        </div>
                    </footer>
                </div>
            </div>

            <div class="file-preview d-flex flex-column overflow-hidden mh-100 gap-4">
                <file-upload
                    v-if="!state.fileLoaded"
                    :model="state.files"
                    class="rounded border-dashed flex-grow-1 d-flex flex-column gap-3 justify-content-center align-items-center clickable"
                    accept="text/plain,text/csv"
                    extensions="dsv,csv,tsv"
                    :directory="false"
                    :multiple="false"
                    :drop="true"
                    @input-file="addFile"
                >
                    <i class="fas fa-fw fa-file-upload fa-4x" />
                    <div class="info fw-bold fs-5">
                        {{ t('main.importer.drop_csv_file') }}
                    </div>
                </file-upload>
                <csv-table
                    v-else
                    ref="csvTableRef"
                    class="flex-grow-1"
                    :content="state.content"
                    :small="true"
                    @parse="e => extractColumns(e)"
                />
            </div>
        </div>
    </div>
</template>


<script>
    import {
        computed,
        nextTick,
        onBeforeUnmount,
        onMounted,
        reactive,
        ref,
        watch,
    } from 'vue';

    import useEntityStore from '@/bootstrap/stores/entity.js';

    import { distance } from 'fastest-levenshtein';

    import EntityAttributeMapping from '@/components/tools/importer/EntityAttributeMapping.vue';
    import EntityImporterSettings from '@/components/tools/importer/EntityImporterSettings.vue';
    import ImporterUpdateState from '@/components/tools/importer/ImporterUpdateState.vue';
    import LoadingButton from '@/components/forms/button/LoadingButton.vue';

    import { useI18n } from 'vue-i18n';
    import { useToast } from '@/plugins/toast.js';

    import {
        importEntityData,
        validateEntityData,
    } from '@/api.js';

    import {
        showImportError,
    } from '@/helpers/modal.js';

    import {
        translateConcept,
    } from '@/helpers/helpers.js';

    import {
        handleUnhandledErrors
    } from '@/bootstrap/http.js';

    import {
        listenToUserChannel,
    } from '@/helpers/websocket.js';


    export default {
        components: {
            EntityImporterSettings,
            EntityAttributeMapping,
            LoadingButton,
            ImporterUpdateState,
        },
        setup(props, context) {
            const { t } = useI18n();
            const entityStore = useEntityStore();

            const csvTableRef = ref(null);

            let toast = null;
            onMounted(() => {
                nextTick(() => {
                    toast = useToast();
                });
            });

            // FUNCTIONS

            const fileReader = new FileReader();
            fileReader.onload = e => {
                if(state.utf8Content && e.target.result.includes('�')) {
                    // if utf-8 parsed content contains � try to re-read it in latin-2
                    state.encoding = 'ISO-8859-2';
                    readContent();
                    return;
                }
                state.fileLoaded = true;
                state.content = e.target.result;
                state.error = '';
            };

            fileReader.onerror = e => {
                resetFileReader(t('main.importer.file_read'));
            };

            fileReader.onabort = e => {
                resetFileReader(t('main.importer.file_read_abort'));
            };

            function resetFileReader(error = '') {
                state.content = '';
                state.fileLoaded = false;
                state.error = error;
            }

            const readContent = _ => {
                if(!state.files || state.files.length == 0) {
                    resetFileReader();
                } else {
                    fileReader.readAsText(state.files[0].file, state.encoding);
                }
            };

            const extractColumns = data => {
                state.availableColumns = data.header;
                state.fileData = data.data;
                state.hasHeaderRow = data.hasHeaderRow;
                state.fileDelimiter = data.delimiter;


                /**
                 * Required for the multselect to work properly.
                 */
                nextTick(() => {
                    guessNameColumn();
                    guessParentColumn();
                    guessAttributeMapping();
                });

            };

            // Columns are guessed when their name is at least this similar
            // (1 = same name, 0 = nothing in common)
            const minimumGuessScore = 0.6;

            const normalizeColumnName = name => String(name ?? '').trim().toLocaleLowerCase();

            /**
             * Words of a column name, e.g. 'entity_name', 'Entity Name' and
             * 'entityName' all give ['entity', 'name'].
             */
            const columnWords = name => String(name ?? '')
                .replace(/(\p{Ll})(\p{Lu})/gu, '$1 $2')
                .toLocaleLowerCase()
                .split(/[^\p{L}\p{N}]+/u)
                .filter(word => word.length > 0);

            const levenshteinSimilarity = (a, b) => {
                const length = Math.max(a.length, b.length);
                if(length === 0) {
                    return 0;
                }
                return 1 - distance(a, b) / length;
            };

            /**
             * Similarity of a name (e.g. 'Name' or an attribute label) and a
             * column, from 0 (nothing in common) to 1 (same name). Uses the
             * Levenshtein distance relative to the longer name, ignoring case.
             * A column that contains the name as one of its words, such as
             * 'entity_name' or 'Gewicht (g)', still counts as a close match.
             */
            const nameSimilarity = (name, column) => {
                const whole = levenshteinSimilarity(normalizeColumnName(name), normalizeColumnName(column));
                const nameWords = columnWords(name);
                const words = columnWords(column);
                if(nameWords.length == 0 || words.length <= nameWords.length) {
                    return whole;
                }

                // Compare the name with each run of words of the same length
                let bestPart = 0;
                for(let i = 0; i + nameWords.length <= words.length; i++) {
                    const part = words.slice(i, i + nameWords.length).join(' ');
                    bestPart = Math.max(bestPart, levenshteinSimilarity(nameWords.join(' '), part));
                }
                // Slightly below a full match, so an exact column name wins
                return Math.max(whole, bestPart * 0.9);
            };

            const guessFrom = function (arr, target) {
                const bestMatch = {
                    col: null,
                    score: 0,
                };
                for(const col of arr) {
                    const score = nameSimilarity(target, col);
                    if(score > bestMatch.score) {
                        bestMatch.col = col;
                        bestMatch.score = score;
                    }
                }

                return bestMatch;
            };

            const guessEntitySetting = (reactive, key, nameList, callback) => {

                const setAndAvailable = Boolean(reactive[key] && state.availableColumns.indexOf(reactive[key]) != -1);

                // If the parent column is already set and available, we don't need to guess
                if(setAndAvailable) {
                    return;
                }

                // If the column is not available (anymore), reset it and guess again
                if(reactive[key]) {
                    reactive[key] = null;
                    callback(null);
                }

                let bestGuess = {
                    col: null,
                    score: 0,
                };
                // The name and the parent can't be the same column
                const otherColumns = [entitySettings.entityName, entitySettings.entityParent].filter(col => !!col);
                const columns = state.availableColumns.filter(col => !otherColumns.includes(col));
                for(const name of nameList) {
                    const guess = guessFrom(columns, name);
                    if(guess.score > bestGuess.score) {
                        bestGuess = guess;
                    }
                }
                if(bestGuess.col && bestGuess.score >= minimumGuessScore) {
                    reactive[key] = bestGuess.col;
                    callback(bestGuess.col);
                }

                return bestGuess;
            };

            const guessNameColumn = _ => {
                guessEntitySetting(entitySettings, 'entityName', ['name', 'key', 'id', 'title', 'bezeichnung', 'titel'], onNameColumnChanged);
            };

            const guessParentColumn = _ => {
                guessEntitySetting(entitySettings, 'entityParent', ['parent', 'path', 'parent path', 'eltern', 'pfad', 'übergeordnet'], onParentColumnChanged);
            };

            /**
             * Maps the unmapped attributes to the columns with the most similar
             * name. The best pairs are taken first and each column is used only
             * once, also the name and parent columns are left out.
             */
            const guessAttributeMapping = _ => {
                const usedColumns = new Set([
                    entitySettings.entityName,
                    entitySettings.entityParent,
                    ...Object.values(attributeSettings.mapping),
                ].filter(col => !!col));

                const candidates = [];
                for(const attr of state.availableAttributes) {
                    if(attributeSettings.mapping[attr.id]) {
                        continue;
                    }

                    const name = translateConcept(attr.thesaurus_url);
                    for(const col of state.availableColumns) {
                        if(usedColumns.has(col)) {
                            continue;
                        }
                        const score = nameSimilarity(name, col);
                        if(score >= minimumGuessScore) {
                            candidates.push({ attr, col, score });
                        }
                    }
                }

                candidates.sort((a, b) => b.score - a.score);
                for(const { attr, col } of candidates) {
                    if(attributeSettings.mapping[attr.id] || usedColumns.has(col)) {
                        continue;
                    }
                    attributeSettings.mapping[attr.id] = col;
                    usedColumns.add(col);
                    onAttributeMappingSelected(attr.id, col);
                }
            };

            const clearAttributeMapping = _ => {
                resetAttributeSettings();
            };

            const mappingCount = computed(_ => {
                const total = state.availableAttributes.length;
                const mapped = state.availableAttributes.filter(attr => !!attributeSettings.mapping[attr.id]).length;
                return {
                    mapped,
                    total,
                    missing: total - mapped,
                };
            });

            const canEditMapping = computed(_ => {
                return state.fileLoaded && !!entitySettings.entityType && !state.inputsDissabled;
            });

            const onEntityTypeSelected = e => {
                if(!e || isNaN(e.id)) {
                    state.availableAttributes = [];
                    return;
                } else {
                    state.availableAttributes = entityStore.getEntityTypeAttributes(e.id, true) || [];
                }
                guessAttributeMapping();
            };

            const onNameColumnChanged = attributeValue => {
                const stats = determineColumnStats(attributeValue);
                state.stats.entityName = stats;
            };

            const onParentColumnChanged = (attributeValue) => {
                const stats = determineColumnStats(attributeValue);
                state.stats.entityParent = stats;
            };

            const onAttributeMappingSelected = (attributeId, attributeValue) => {
                const stats = determineColumnStats(attributeValue);
                state.stats.attributes[attributeId] = stats;
            };

            const determineColumnStats = (columnName) => {
                if(state.availableColumns.indexOf(columnName) == -1) {
                    return {
                        missing: 0,
                        total: 0,
                    };
                }

                const emptyValues = state.fileData.filter(fd => fd[columnName] == '');
                return {
                    missing: emptyValues.length,
                    total: state.fileData.length,
                };
            };

            const buildFormData = _ => {
                const data = new FormData();
                data.append('file', state.files[0].file);
                data.append('metadata', JSON.stringify({
                    delimiter: state.fileDelimiter,
                    has_header_row: state.hasHeaderRow,
                    encoding: state.encoding,
                }));
                const postData = {
                    name_column: entitySettings.entityName,
                    entity_type_id: entitySettings.entityType.id,
                    attributes: attributeSettings.mapping,
                };
                if(!!entitySettings.entityParent) {
                    postData['parent_column'] = entitySettings.entityParent;
                }
                data.append('data', JSON.stringify(postData));
                return data;
            };

            const validate = _ => {
                state.validating = true;
                const formData = buildFormData();
                validateEntityData(formData)
                    .then(data => {
                        state.validated = true;
                        state.error = '';
                        state.validationData = data.summary;
                        state.validationErrors = data.errors;
                    })
                    .catch(axiosError => {
                        console.error(axiosError);
                    })
                    .finally(_ => state.validating = false);
            };

            // Progress: the upload itself is reported by axios, the import on the
            // server sends EntityImportProgress events over websockets.
            let stopListeningToProgress = null;
            let progressClock = null;
            const formatDuration = ms => {
                const seconds = Math.floor((ms || 0) / 1000);
                const minutes = Math.floor(seconds / 60);
                return `${String(minutes).padStart(2, '0')}:${String(seconds % 60).padStart(2, '0')}`;
            };
            const stopProgress = _ => {
                stopListeningToProgress?.();
                stopListeningToProgress = null;
                clearInterval(progressClock);
                progressClock = null;
                if(state.progress.startedAt) {
                    state.progress.elapsedMs = Date.now() - state.progress.startedAt;
                }
            };
            const startProgress = progressId => {
                stopProgress();
                state.progress = {
                    phase: 'uploading',
                    percent: 0,
                    rows: 0,
                    startedAt: Date.now(),
                    elapsedMs: 0,
                };
                progressClock = setInterval(_ => {
                    state.progress.elapsedMs = Date.now() - state.progress.startedAt;
                }, 250);
                try {
                    stopListeningToProgress = listenToUserChannel('EntityImportProgress', progress => {
                        // The final state is set by the import response
                        if(progress.progress_id != progressId || !state.uploading) return;
                        if(!['importing', 'saving'].includes(progress.phase)) return;
                        state.progress.phase = progress.phase;
                        state.progress.percent = progress.percent;
                        state.progress.rows = progress.rows;
                    });
                } catch(e) {
                    // No websocket connection, the import works without progress
                    console.error(e);
                }
            };
            const onUploadProgress = event => {
                if(!event.total) return;
                if(event.loaded < event.total) {
                    state.progress.percent = Math.round(100 * event.loaded / event.total);
                } else if(state.progress.phase == 'uploading') {
                    state.progress.phase = 'importing';
                    state.progress.percent = 0;
                }
            };
            onBeforeUnmount(_ => stopProgress());

            const upload = _ => {
                state.uploading = true;
                const formData = buildFormData();
                const progressId = `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}`;
                formData.append('progress_id', progressId);
                startProgress(progressId);

                // Success and failure are handled separately, so an error while
                // updating the UI after a successful import is not shown as a
                // failed import.
                importEntityData(formData, onUploadProgress).then(data => {
                    stopProgress();
                    state.uploading = false;
                    state.imported = true;
                    state.progress.phase = 'done';
                    state.progress.percent = 100;
                    state.progress.rows = data.entities.length;

                    try {
                        toast.$toast(t('main.importer.success', {
                            cnt: data.entities.length
                        }, data.entities.length), '', {
                            duration: 2500,
                            autohide: true,
                            channel: 'success',
                            icon: true,
                            simple: true,
                        });
                    } catch(e) {
                        console.error(e);
                    }
                    // Reload the affected parts of the entity tree
                    entityStore.addImportedEntities(data.created || []).catch(e => console.error(e));
                }, axiosError => {
                    stopProgress();
                    state.uploading = false;
                    state.progress.phase = 'failed';
                    if(!axiosError?.response) {
                        // No response, e.g. the connection was lost
                        console.error(axiosError);
                        return;
                    }
                    handleUnhandledErrors(axiosError, (e) => {
                        showImportError({
                            message: e.response.data.error,
                            data: e.response.data.data,
                        });
                    });
                });
            };
            const addFile = (file) => {
                if(file) {
                    state.files = [file];
                    readContent();
                }
            };

            const entitySettings = reactive({
                entityType: null,
                entityName: null,
                entityParent: null,
            });

            function resetEntitySettings() {
                state.stats.entityName = { missing: 0, total: 0 };
                state.stats.entityParent = { missing: 0, total: 0 };
                entitySettings.entityType = null;
                entitySettings.entityName = null;
                entitySettings.entityParent = null;
            }

            const attributeSettings = reactive({
                // autoComplete: true,
                mapping: {},
            });

            function resetAttributeSettings() {
                state.stats.attributes = {};
                attributeSettings.mapping = {};
            }

            //
            const resetImportState = _ => {
                resetValidation();
                resetImport();
            };

            const cancelImport = _ => {
                resetSettings();
                resetImportState();
            };

            const resetImport = _ => {
                stopProgress();
                state.uploading = false;
                state.imported = false;
                state.progress = { phase: '', percent: 0, rows: 0, startedAt: null, elapsedMs: 0 };
            };

            const resetValidation = _ => {
                state.validating = false;
                state.validated = false;
                state.validationData = {
                    create: 0,
                    update: 0,
                    conflict: 0,
                    total: 0
                };

                resetImport();
            };

            const resetSettings = _ => {
                resetEntitySettings();
                resetAttributeSettings();
            };

            const removeFile = _ => {
                state.files = [];
                state.fileData = [];
                state.content = '';
                state.error = '';
                state.fileLoaded = false;
                state.availableColumns = [];
                state.availableAttributes = [];
                state.stats.entityName = { missing: 0, total: 0 };
                state.stats.entityParent = { missing: 0, total: 0 };
                state.stats.attributes = {};

                cancelImport();
            };

            const availableEntityTypes = computed(_ => Object.values(entityStore.entityTypes));
            const state = reactive({
                files: [],
                fileData: [],
                fileDelimiter: '',
                hasHeaderRow: true,
                content: '',
                encoding: 'UTF-8',
                fileLoaded: false,
                availableColumns: [],
                availableAttributes: [],
                stats: {
                    entityName: { missing: 0, total: 0 },
                    entityParent: { missing: 0, total: 0 },
                    attributes: {},
                },
                utf8Content: computed(_ => state.encoding == 'UTF-8'),
                dataMissing: computed(_ => {
                    return !entitySettings.entityType || !entitySettings.entityName || state.stats.entityName.missing > 0;
                }),
                inputsDissabled: computed(_ => {
                    return state.validated || state.uploading || state.imported;
                }),
                csvTableCollapsed: computed(_ => state.fileLoaded && !csvTableRef.value?.csvSettings?.showPreview),
                uploading: false,
                imported: false,
                progress: {
                    phase: '',
                    percent: 0,
                    rows: 0,
                    startedAt: null,
                    elapsedMs: 0,
                },
                validating: false,
                validated: false,
                validationErrors: [],
                validationData: {
                    create: 0,
                    update: 0,
                    conflict: 0,
                    total: 0
                },
            });

            watch(() => entitySettings.entityType, entityType => {
                onEntityTypeSelected(entityType);
            });

            const canValidate = computed(_ => {
                return state.fileLoaded && !state.dataMissing && !state.validated;
            });

            const validationIsValid = computed(_ => {
                // If there are multiple matches for single rows.
                if(state.validationData.conflict > 0) {
                    return false;
                }

                // If there are no values at all
                if(state.validationData.create == 0 && state.validationData.update == 0) {
                    return false;
                }

                return true;
            });

            const canImport = computed(_ => {
                return state.fileLoaded && !state.dataMissing && state.validated && validationIsValid.value && !state.uploading && !state.imported;
            });

            const cardHeaderClasses = ['card-header', 'd-flex', 'justify-content-between'];

            // RETURN
            return {
                t,
                // LOCAL
                canImport,
                canValidate,
                cardHeaderClasses,
                canEditMapping,
                clearAttributeMapping,
                guessAttributeMapping,
                mappingCount,
                addFile,
                cancelImport,
                extractColumns,
                formatDuration,
                onAttributeMappingSelected,
                onEntityTypeSelected,
                onNameColumnChanged,
                onParentColumnChanged,
                removeFile,
                upload,
                validate,
                resetValidation,
                // STATE
                availableEntityTypes,
                state,
                entitySettings,
                attributeSettings,
                // REFS
                csvTableRef,
            };
        },
    };
</script>

<style>
    .data-importer {

        th,
        td {
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            max-width: 10rem;
        }

        .table-responsive {
            overflow-x: visible !important;
        }

        .entity-attribute-mapping {
            display: grid;
            grid-auto-columns: minmax();
        }
    }
</style>



<style
    scoped
    lang="scss"
>
    .controls {
        display: grid;
        grid-template-columns: 1fr 2fr 1fr;
        gap: 1rem;
        position: relative;
        overflow: hidden;
    }

    .layout {
        display: grid;
        grid-template-rows: 1fr min-content;
        gap: 1rem;

        &.limited {
            grid-template-rows: fit-content(50%) minmax(min-content, 1fr);
        }
    }

    .entity-attribute-mapping {
        display: grid !important;
        grid-template-columns: 1fr 1fr 1fr;
        align-items: flex-end;
    }

    @media screen and (max-width: 1920px) {
        .entity-attribute-mapping {
            grid-template-columns: 1fr 1fr;
        }
    }

    @media (max-width: 768px) {

        .card {
            overflow-y: visible !important;
        }

        .file-preview,
        .controls {
            grid-template-columns: 1fr;
            overflow-y: auto;
            padding: 1rem;
            border: 1px solid var(--bs-border-color-translucent);
            border-radius: var(--bs-border-radius);
        }

        .entity-attribute-mapping {
            grid-template-columns: 1fr;
        }
    }
</style>