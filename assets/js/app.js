(function () {
    const PAGE_LOADER_KEY = 'kpk_page_loader';
    const PAGE_LOADER_PCT_KEY = 'kpk_page_loader_pct';
    const PAGE_LOADER_WATCHDOG_MS = 120000;
    const HEAVY_PAGE_RE = /\/(glaz|summary|performance_indicators|rating|subject_performance|gradebook|grades|record_books?|manual_brs_gradebook|report|parent_reports|monthly_report|characteristics|activities|attendance|absence_rating|group_attendance|daily_attendance|all_students|stats|logs|students|teachers)\.php(?:$|\?)/i;
    const FILE_DOWNLOAD_RE = /(?:^|\/)(?:[^/?#]*(?:_export|_pdf|export_word)|[^/?#]*pdf)\.php(?:$|\?)/i;
    let pageLoaderWatchdog = 0;
    let pageLoaderCreep = 0;
    let pageLoaderPercent = 0;
    let pageLoaderNavigating = false;

    const readStoredLoaderPercent = () => {
        try {
            const value = Number(sessionStorage.getItem(PAGE_LOADER_PCT_KEY) || '0');
            return Number.isFinite(value) ? value : 0;
        } catch (e) {
            return 0;
        }
    };

    const renderPageLoaderPercent = (value) => {
        pageLoaderPercent = Math.max(pageLoaderPercent, Math.min(100, Math.round(value)));
        const label = document.querySelector('[data-page-loader-percent]');
        const bar = document.querySelector('[data-page-loader-bar]');
        const loader = document.getElementById('pageLoader');
        if (label) {
            label.textContent = pageLoaderPercent + '%';
        }
        if (bar) {
            bar.style.width = pageLoaderPercent + '%';
        }
        if (loader) {
            loader.setAttribute('aria-valuenow', String(pageLoaderPercent));
        }
        try {
            sessionStorage.setItem(PAGE_LOADER_PCT_KEY, String(pageLoaderPercent));
        } catch (e) {
            // ignore
        }
    };

    const stopPageLoaderCreep = () => {
        window.clearInterval(pageLoaderCreep);
        pageLoaderCreep = 0;
    };

    const startPageLoaderCreep = (limit) => {
        stopPageLoaderCreep();
        pageLoaderCreep = window.setInterval(() => {
            if (pageLoaderPercent >= limit) {
                return;
            }
            const step = pageLoaderPercent < 45 ? 2 : 1;
            renderPageLoaderPercent(Math.min(limit, pageLoaderPercent + step));
        }, 160);
    };

    const hidePageLoader = () => {
        window.clearTimeout(pageLoaderWatchdog);
        pageLoaderWatchdog = 0;
        stopPageLoaderCreep();
        pageLoaderNavigating = false;
        pageLoaderPercent = 0;
        try {
            sessionStorage.removeItem(PAGE_LOADER_KEY);
            sessionStorage.removeItem(PAGE_LOADER_PCT_KEY);
        } catch (e) {
            // ignore
        }
        document.documentElement.classList.remove('page-loader-on');
        const loader = document.getElementById('pageLoader');
        if (loader) {
            loader.setAttribute('aria-busy', 'false');
            loader.setAttribute('aria-valuenow', '0');
        }
    };

    const showPageLoader = (message) => {
        pageLoaderNavigating = false;
        pageLoaderPercent = 0;
        try {
            sessionStorage.setItem(PAGE_LOADER_KEY, '1');
        } catch (e) {
            // ignore
        }
        document.documentElement.classList.add('page-loader-on');
        const text = document.querySelector('[data-page-loader-text]');
        if (text && message) {
            text.textContent = message;
        }
        const loader = document.getElementById('pageLoader');
        if (loader) {
            loader.setAttribute('aria-busy', 'true');
        }
        renderPageLoaderPercent(1);
        startPageLoaderCreep(90);
        window.clearTimeout(pageLoaderWatchdog);
        pageLoaderWatchdog = window.setTimeout(() => {
            if (!pageLoaderNavigating) {
                hidePageLoader();
            }
        }, PAGE_LOADER_WATCHDOG_MS);
    };

    window.addEventListener('beforeunload', () => {
        pageLoaderNavigating = true;
        window.clearTimeout(pageLoaderWatchdog);
        pageLoaderWatchdog = 0;
    });

    const shouldShowLoaderForUrl = (url) => HEAVY_PAGE_RE.test(url.pathname) && !FILE_DOWNLOAD_RE.test(url.pathname);

    const isDownloadSubmitter = (submitter) => {
        if (!(submitter instanceof HTMLElement)) {
            return false;
        }
        if (submitter.dataset.noLoader !== undefined) {
            return true;
        }
        const value = (submitter.getAttribute('value') || '').toLowerCase();
        const name = (submitter.getAttribute('name') || '').toLowerCase();
        return value === 'download' || name === 'download' || /(?:^|_)(download|export)(?:$|_)/i.test(value + '_' + name);
    };

    document.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }
        const link = event.target.closest('a[href]');
        if (!link || link.hasAttribute('download') || link.getAttribute('target') === '_blank') {
            return;
        }
        if (link.dataset.noLoader !== undefined) {
            return;
        }
        const href = link.getAttribute('href') || '';
        if (href === '' || href.startsWith('#') || href.toLowerCase().startsWith('javascript:')) {
            return;
        }
        let url;
        try {
            url = new URL(link.href, window.location.href);
        } catch (e) {
            return;
        }
        if (url.origin !== window.location.origin) {
            return;
        }
        if (url.pathname === window.location.pathname && url.search === window.location.search && url.hash !== '') {
            return;
        }
        if (FILE_DOWNLOAD_RE.test(url.pathname)) {
            return;
        }
        if (link.dataset.pageLoader !== undefined || shouldShowLoaderForUrl(url)) {
            showPageLoader('Загрузка…');
        }
    }, true);

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || form.dataset.noLoader !== undefined) {
            return;
        }
        if (isDownloadSubmitter(event.submitter)) {
            return;
        }
        let url;
        try {
            url = new URL(form.getAttribute('action') || window.location.href, window.location.href);
        } catch (e) {
            return;
        }
        if (FILE_DOWNLOAD_RE.test(url.pathname)) {
            return;
        }
        if (form.dataset.pageLoader !== undefined || shouldShowLoaderForUrl(url)) {
            showPageLoader('Загрузка…');
        }
    }, true);

    const finishPageLoader = () => {
        renderPageLoaderPercent(100);
        window.setTimeout(hidePageLoader, 140);
    };

    const loaderWasRequested = () => {
        if (document.documentElement.classList.contains('page-loader-on')) {
            return true;
        }
        try {
            return sessionStorage.getItem(PAGE_LOADER_KEY) === '1';
        } catch (e) {
            return false;
        }
    };

    if (loaderWasRequested() || (document.body && document.body.dataset.pageLoaderAuto !== undefined)) {
        document.documentElement.classList.add('page-loader-on');
        renderPageLoaderPercent(Math.max(readStoredLoaderPercent(), 72));
        startPageLoaderCreep(96);
    }

    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            hidePageLoader();
        }
    });

    window.addEventListener('pagehide', () => {
        window.clearTimeout(pageLoaderWatchdog);
        pageLoaderWatchdog = 0;
        stopPageLoaderCreep();
        try {
            sessionStorage.setItem(PAGE_LOADER_PCT_KEY, String(Math.max(pageLoaderPercent, 72)));
        } catch (e) {
            // ignore
        }
    });

    if (document.readyState === 'complete') {
        if (loaderWasRequested() || document.documentElement.classList.contains('page-loader-on')) {
            finishPageLoader();
        } else {
            hidePageLoader();
        }
    } else {
        window.addEventListener('load', () => {
            if (loaderWasRequested() || document.documentElement.classList.contains('page-loader-on')) {
                finishPageLoader();
            } else {
                hidePageLoader();
            }
        });
    }

    const generatePasswordValue = (length = 8) => {
        const chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789';
        let password = '';
        for (let i = 0; i < length; i += 1) {
            password += chars.charAt(Math.floor(Math.random() * chars.length));
        }
        return password;
    };

    const resolvePasswordFields = (button) => {
        const form = button.closest('form');
        const passwordId = button.getAttribute('data-password-target') || 'password';
        const confirmId = button.getAttribute('data-password-confirm-target') || 'password_confirm';

        let passwordInput = document.getElementById(passwordId);
        let confirmInput = document.getElementById(confirmId);

        if (!passwordInput && form) {
            passwordInput = form.querySelector('input[name="' + passwordId + '"]');
        }
        if (!confirmInput && form) {
            confirmInput = form.querySelector('input[name="' + confirmId + '"]');
        }

        return { passwordInput, confirmInput };
    };

    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-generate-password]');
        if (!button) {
            return;
        }

        event.preventDefault();
        const { passwordInput, confirmInput } = resolvePasswordFields(button);
        if (!passwordInput) {
            return;
        }

        const password = generatePasswordValue();
        passwordInput.value = password;
        if (confirmInput) {
            confirmInput.value = password;
        }
        passwordInput.dispatchEvent(new Event('input', { bubbles: true }));
        passwordInput.focus();
        if (typeof passwordInput.select === 'function') {
            passwordInput.select();
        }
    });
})();

function isKpkMobileAppClient() {
    try {
        const cap = globalThis.Capacitor;
        if (cap && typeof cap.isNativePlatform === 'function' && cap.isNativePlatform()) {
            return true;
        }
    } catch (e) {
        // ignore
    }
    try {
        if (document.cookie.split(';').some((part) => part.trim() === 'kpk_client=app')) {
            return true;
        }
    } catch (e) {
        // ignore
    }
    // InAppBrowser / системный WebView Android (в обычном Chrome маркера wv нет)
    try {
        return /;\s*wv\)/i.test(navigator.userAgent || '');
    } catch (e) {
        return false;
    }
}

document.addEventListener('DOMContentLoaded', () => {
    const syncGradebookWrap = (wrap) => {
        const table = wrap.querySelector('table.gradebook-table');
        if (!table) {
            return;
        }
        const subjectCols = table.querySelectorAll('thead th.gradebook-table__subject-col').length;
        table.style.setProperty('--gradebook-cols', String(subjectCols));
        wrap.classList.remove('gradebook-wrap--scroll');
        // После применения ширины решаем, нужен ли реальный горизонтальный скролл.
        requestAnimationFrame(() => {
            const needScroll = wrap.scrollWidth > wrap.clientWidth + 2;
            wrap.classList.toggle('gradebook-wrap--scroll', needScroll);
        });
    };

    const gradebookWraps = Array.from(document.querySelectorAll('.table-wrap')).filter((wrap) => (
        wrap.querySelector('table.gradebook-table')
    ));
    gradebookWraps.forEach((wrap) => {
        syncGradebookWrap(wrap);
        if (typeof ResizeObserver !== 'undefined') {
            new ResizeObserver(() => syncGradebookWrap(wrap)).observe(wrap);
        }
    });
    window.addEventListener('resize', () => {
        gradebookWraps.forEach(syncGradebookWrap);
    });

    const rustoreLink = document.querySelector('[data-rustore-link]');
    if (rustoreLink && !isKpkMobileAppClient()) {
        rustoreLink.hidden = false;
    }

    const passwordForms = document.querySelectorAll('form');

    passwordForms.forEach((form) => {
        const confirm = form.querySelector('#password_confirm, #new_password_confirm');
        const password = form.querySelector('#password, #new_password');

        if (confirm && password) {
            form.addEventListener('submit', (event) => {
                if (password.value !== confirm.value) {
                    event.preventDefault();
                    alert('Пароли не совпадают.');
                    confirm.focus();
                }
            });
        }

        const roleCheckboxes = form.querySelectorAll('input[name="staff_roles[]"]');
        if (roleCheckboxes.length > 0) {
            form.addEventListener('submit', (event) => {
                const checked = Array.from(roleCheckboxes).some((item) => item.checked);
                if (!checked) {
                    event.preventDefault();
                    alert('Выберите хотя бы одну роль.');
                }
            });
        }
    });

    const gradebook = document.querySelector('[data-gradebook]');
    if (gradebook) {
        const saveUrl = gradebook.dataset.saveUrl;
        const csrfToken = gradebook.dataset.csrf;
        const statusNode = gradebook.querySelector('[data-gradebook-status]');
        const assessedNode = document.querySelector('[data-summary-assessed]');
        const absoluteNode = document.querySelector('[data-summary-absolute]');
        const qualityNode = document.querySelector('[data-summary-quality]');
        const listsRoot = document.querySelector('[data-gradebook-lists]');
        const cells = () => Array.from(gradebook.querySelectorAll('.gradebook-table__grade-cell'));

        const setStatus = (message, state = '') => {
            if (!statusNode) {
                return;
            }

            statusNode.textContent = message;
            statusNode.dataset.state = state;
        };

        const normalizeGradeText = (value) => value.replace(/\s+/g, '');

        const getValidGrade = (value) => {
            const trimmed = normalizeGradeText(value);

            if (trimmed === '') {
                return '';
            }

            return /^[2-5]$/.test(trimmed) ? trimmed : null;
        };

        const getCellPosition = (cell) => {
            const row = cell.parentElement;
            const body = row.parentElement;

            return {
                row: row.rowIndex - 1,
                col: cell.cellIndex - 1,
            };
        };

        const focusCellAt = (rowIndex, colIndex) => {
            const body = gradebook.querySelector('.gradebook-table tbody');
            if (!body || !body.rows[rowIndex]) {
                return null;
            }

            const cell = body.rows[rowIndex].cells[colIndex + 1];
            if (!cell || !cell.classList.contains('gradebook-table__grade-cell')) {
                return null;
            }

            cell.focus();
            const range = document.createRange();
            range.selectNodeContents(cell);
            range.collapse(false);
            const selection = window.getSelection();
            selection.removeAllRanges();
            selection.addRange(range);

            return cell;
        };

        const moveFocus = (cell, rowDelta, colDelta) => {
            const { row, col } = getCellPosition(cell);
            return focusCellAt(row + rowDelta, col + colDelta);
        };

        const renderStudentList = (container, items, withSubjects = false) => {
            if (!container) {
                return;
            }

            container.replaceChildren();

            if (!items.length) {
                const empty = document.createElement('p');
                empty.className = 'text-muted';
                empty.textContent = 'Нет студентов';
                container.appendChild(empty);
                return;
            }

            const list = document.createElement('ul');
            list.className = 'gradebook-lists__items';

            items.forEach((item) => {
                const row = document.createElement('li');
                row.className = 'gradebook-lists__item';

                const name = document.createElement('strong');
                name.textContent = item.full_name;
                row.appendChild(name);

                if (withSubjects && item.subjects?.length) {
                    const subjects = document.createElement('span');
                    subjects.className = 'gradebook-lists__subjects text-muted';
                    subjects.textContent = item.subjects.join(', ');
                    row.appendChild(subjects);
                }

                list.appendChild(row);
            });

            container.appendChild(list);
        };

        const renderStudentLists = (lists) => {
            if (!listsRoot || !lists) {
                return;
            }

            renderStudentList(listsRoot.querySelector('[data-list-twos]'), lists.with_twos || [], true);
            renderStudentList(listsRoot.querySelector('[data-list-good]'), lists.only_good || []);
            renderStudentList(listsRoot.querySelector('[data-list-excellent]'), lists.excellent || []);
        };

        const saveCell = async (cell) => {
            let nextValue = normalizeGradeText(cell.textContent);
            let validValue = getValidGrade(nextValue);

            if (validValue === null) {
                cell.textContent = '';
                validValue = '';
                nextValue = '';
            }

            if (nextValue === (cell.dataset.original || '')) {
                return true;
            }

            cell.dataset.saving = '1';
            setStatus('Сохранение...', 'saving');

            const formData = new FormData();
            formData.append('csrf_token', csrfToken);
            formData.append('student_id', cell.dataset.studentId);
            formData.append('curriculum_item_id', cell.dataset.itemId);
            formData.append('grade', validValue);

            try {
                const response = await fetch(saveUrl, {
                    method: 'POST',
                    body: formData,
                });
                const data = await response.json();

                if (!response.ok || !data.success) {
                    throw new Error(data.error || 'Не удалось сохранить оценку.');
                }

                cell.dataset.original = data.grade;
                cell.textContent = data.grade;

                if (assessedNode) {
                    assessedNode.textContent = `${data.summary.assessed_students} из ${data.summary.total_students}`;
                }

                if (absoluteNode) {
                    absoluteNode.textContent = `${data.summary.absolute_percent}%`;
                }

                if (qualityNode) {
                    qualityNode.textContent = `${data.summary.quality_percent}%`;
                }

                renderStudentLists(data.lists);

                setStatus('Оценка сохранена.', 'success');
                return true;
            } catch (error) {
                cell.textContent = cell.dataset.original || '';
                setStatus(error.message || 'Ошибка сохранения.', 'error');
                return false;
            } finally {
                delete cell.dataset.saving;
            }
        };

        cells().forEach((cell) => {
            cell.addEventListener('input', () => {
                let value = normalizeGradeText(cell.textContent);

                if (value.length > 1) {
                    value = value.slice(-1);
                }

                if (value !== '' && !/^[2-5]$/.test(value)) {
                    cell.textContent = '';
                    return;
                }

                cell.textContent = value;
            });

            cell.addEventListener('keydown', async (event) => {
                const arrows = ['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight'];

                if (arrows.includes(event.key)) {
                    event.preventDefault();

                    if (cell.dataset.saving) {
                        return;
                    }

                    await saveCell(cell);

                    const moves = {
                        ArrowUp: [-1, 0],
                        ArrowDown: [1, 0],
                        ArrowLeft: [0, -1],
                        ArrowRight: [0, 1],
                    };
                    const [rowDelta, colDelta] = moves[event.key];
                    moveFocus(cell, rowDelta, colDelta);
                    return;
                }

                if (event.key === 'Enter') {
                    event.preventDefault();
                    cell.blur();
                }
            });

            cell.addEventListener('blur', () => {
                if (!cell.dataset.saving) {
                    saveCell(cell);
                }
            });

            cell.addEventListener('paste', (event) => {
                event.preventDefault();
                const text = normalizeGradeText(event.clipboardData.getData('text'));
                cell.textContent = /^[2-5]$/.test(text) ? text : '';
            });
        });
    }

    const attendanceToggle = document.querySelector('[data-attendance-add-toggle]');
    const attendanceForm = document.querySelector('[data-attendance-form]');
    const attendanceCancel = document.querySelector('[data-attendance-cancel]');

    const hideAttendanceForm = () => {
        if (!attendanceForm) {
            return;
        }
        attendanceForm.classList.add('attendance-form--hidden');
        if (attendanceToggle) {
            attendanceToggle.textContent = 'Добавить дату';
        }
    };

    if (attendanceToggle && attendanceForm) {
        attendanceToggle.addEventListener('click', () => {
            const hidden = attendanceForm.classList.toggle('attendance-form--hidden');
            attendanceToggle.textContent = hidden ? 'Добавить дату' : 'Скрыть форму';
        });
    }

    if (attendanceCancel) {
        attendanceCancel.addEventListener('click', hideAttendanceForm);
    }

    attendanceForm?.addEventListener('blur', (event) => {
        const input = event.target.closest('.attendance-input-num');
        if (!input || input.value.trim() !== '') {
            return;
        }
        input.value = '0';
    }, true);

    const initTableColHover = (table) => {
        let activeCol = -1;

        const clearColHover = () => {
            if (activeCol < 0) {
                return;
            }
            table.querySelectorAll('.is-col-hover').forEach((cell) => {
                cell.classList.remove('is-col-hover');
            });
            activeCol = -1;
        };

        const setColHover = (colIndex) => {
            if (
                colIndex === activeCol
                && colIndex >= 0
                && table.querySelector(`tr > :nth-child(${colIndex + 1}).is-col-hover`)
            ) {
                return;
            }
            clearColHover();
            if (colIndex < 0) {
                return;
            }
            activeCol = colIndex;
            table.querySelectorAll(`tr > :nth-child(${colIndex + 1})`).forEach((cell) => {
                cell.classList.add('is-col-hover');
            });
        };

        table.addEventListener('mouseover', (event) => {
            if (table.closest('.journal-table-wrap.is-dragging, .attendance-table-wrap.is-dragging')) {
                return;
            }
            const cell = event.target instanceof Element
                ? event.target.closest('th, td')
                : null;
            if (!cell || !table.contains(cell)) {
                return;
            }
            setColHover(cell.cellIndex);
        });

        table.addEventListener('mouseleave', () => {
            clearColHover();
        });
    };

    document.querySelectorAll('.attendance-table, .journal-table').forEach(initTableColHover);

    const journal = document.querySelector('[data-journal]');
    if (journal) {
        const saveUrl = journal.dataset.saveUrl;
        const csrfToken = journal.dataset.csrf;
        const statusNode = journal.querySelector('[data-journal-status]');
        const focusLessonId = journal.dataset.focusLesson || '';
        const wrap = journal.querySelector('.journal-table-wrap');
        const lessonCols = journal.querySelectorAll('[data-journal-lesson-col]');
        const focusCol = focusLessonId
            ? journal.querySelector(`[data-journal-lesson-col="${focusLessonId}"]`)
            : (lessonCols.length > 0 ? lessonCols[lessonCols.length - 1] : null);

        if (focusCol && wrap) {
            const scrollToLessonCol = () => {
                const wrapRect = wrap.getBoundingClientRect();
                const colRect = focusCol.getBoundingClientRect();
                const targetLeft = wrap.scrollLeft + (colRect.left - wrapRect.left)
                    - (wrap.clientWidth / 2) + (colRect.width / 2);
                wrap.scrollTo({
                    left: Math.max(0, targetLeft),
                    behavior: focusLessonId ? 'smooth' : 'auto',
                });
                if (focusLessonId) {
                    focusCol.classList.add('journal-table__lesson-col--focus');
                    window.setTimeout(() => {
                        focusCol.classList.remove('journal-table__lesson-col--focus');
                    }, 1800);
                }
            };

            requestAnimationFrame(scrollToLessonCol);

            if (focusLessonId && window.history && window.history.replaceState) {
                const url = new URL(window.location.href);
                url.searchParams.delete('focus_lesson');
                window.history.replaceState({}, '', url.pathname + url.search + url.hash);
            }
        }

        const setStatus = (message, state = '') => {
            if (!statusNode) {
                return;
            }

            statusNode.textContent = message;
            statusNode.dataset.state = state;
        };

        const updateTotals = (totals) => {
            if (!totals) {
                return;
            }

            Object.keys(totals).forEach((studentId) => {
                const node = journal.querySelector(`[data-journal-total="${studentId}"]`);
                if (!node) {
                    return;
                }

                const total = totals[studentId];
                if (total && typeof total === 'object' && typeof total.html === 'string') {
                    node.innerHTML = total.html;
                    return;
                }

                node.textContent = total || '';
            });
        };

        const closeAllMenus = (except = null) => {
            journal.querySelectorAll('[data-mark-menu]').forEach((menu) => {
                if (menu === except) {
                    return;
                }

                menu.hidden = true;
                const trigger = menu.parentElement.querySelector('[data-mark-trigger]');
                if (trigger) {
                    trigger.setAttribute('aria-expanded', 'false');
                }
            });
        };

        const syncCellUi = (cell) => {
            const mark = cell.dataset.mark || '';
            const present = mark !== 'Н';
            const hasGrade = ['2', '3', '4', '5'].includes(mark);
            const canActivity = present && hasGrade;
            const canLate = present;
            const trigger = cell.querySelector('[data-mark-trigger]');
            const activityBtn = cell.querySelector('[data-flag="activity"]');
            const lateBtn = cell.querySelector('[data-flag="late"]');

            if (!canActivity) {
                cell.dataset.activity = '0';
            }
            if (!canLate) {
                cell.dataset.late = '0';
            }

            if (trigger) {
                trigger.textContent = mark === '' ? '—' : mark;
                trigger.classList.toggle('journal-mark__trigger--set', mark !== '');
                trigger.classList.toggle('journal-mark__trigger--absent', mark === 'Н');
            }

            cell.querySelectorAll('[data-mark-option]').forEach((option) => {
                option.classList.toggle(
                    'journal-mark__option--active',
                    (option.dataset.markOption || '') === mark
                );
            });

            if (activityBtn) {
                const on = cell.dataset.activity === '1';
                activityBtn.classList.toggle('journal-flag--on', on);
                activityBtn.classList.toggle('journal-flag--disabled', !canActivity);
                activityBtn.disabled = !canActivity;
                activityBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
                activityBtn.title = canActivity
                    ? 'Активность'
                    : 'Активность доступна при оценке 2–5';
            }

            if (lateBtn) {
                const on = cell.dataset.late === '1';
                lateBtn.classList.toggle('journal-flag--on', on);
                lateBtn.classList.toggle('journal-flag--disabled', !canLate);
                lateBtn.disabled = !canLate;
                lateBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
                lateBtn.title = canLate
                    ? 'Опоздание'
                    : 'Опоздание недоступно при пропуске (Н)';
            }
        };

        const saveCell = async (cell) => {
            if (cell.dataset.saving === '1') {
                return false;
            }

            cell.dataset.saving = '1';
            setStatus('Сохранение...', 'saving');

            const formData = new FormData();
            formData.append('csrf_token', csrfToken);
            formData.append('student_id', cell.dataset.studentId);
            formData.append('lesson_id', cell.dataset.lessonId);
            formData.append('mark', cell.dataset.mark || '');
            formData.append('activity', cell.dataset.activity === '1' ? '1' : '0');
            formData.append('late', cell.dataset.late === '1' ? '1' : '0');

            try {
                const response = await fetch(saveUrl, {
                    method: 'POST',
                    body: formData,
                });
                const data = await response.json();

                if (!response.ok || !data.success) {
                    throw new Error(data.error || 'Не удалось сохранить отметку.');
                }

                cell.dataset.mark = data.entry.mark || '';
                cell.dataset.activity = data.entry.activity ? '1' : '0';
                cell.dataset.late = data.entry.late ? '1' : '0';
                syncCellUi(cell);
                updateTotals(data.totals);
                setStatus('Отметка сохранена.', 'success');
                return true;
            } catch (error) {
                setStatus(error.message || 'Ошибка сохранения.', 'error');
                return false;
            } finally {
                delete cell.dataset.saving;
            }
        };

        journal.querySelectorAll('[data-journal-cell]').forEach((cell) => {
            const trigger = cell.querySelector('[data-mark-trigger]');
            const menu = cell.querySelector('[data-mark-menu]');

            if (trigger && menu) {
                trigger.addEventListener('click', (event) => {
                    event.stopPropagation();
                    const willOpen = menu.hidden;
                    closeAllMenus(willOpen ? menu : null);
                    menu.hidden = !willOpen;
                    trigger.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
                });
            }

            cell.querySelectorAll('[data-mark-option]').forEach((option) => {
                option.addEventListener('click', async (event) => {
                    event.stopPropagation();
                    cell.dataset.mark = option.dataset.markOption || '';
                    closeAllMenus();
                    syncCellUi(cell);
                    await saveCell(cell);
                });
            });

            cell.querySelectorAll('[data-flag]').forEach((button) => {
                button.addEventListener('click', async (event) => {
                    event.stopPropagation();
                    if (button.disabled) {
                        return;
                    }

                    const flag = button.dataset.flag;
                    const key = flag === 'activity' ? 'activity' : 'late';
                    cell.dataset[key] = cell.dataset[key] === '1' ? '0' : '1';
                    syncCellUi(cell);
                    await saveCell(cell);
                });
            });

            syncCellUi(cell);
        });

        document.addEventListener('click', () => closeAllMenus());
    }

    document.querySelectorAll('.journal-table-wrap, .attendance-table-wrap').forEach((wrap) => {
        let isDragging = false;
        let startX = 0;
        let startScrollLeft = 0;
        let moved = false;

        const isInteractive = (target) => {
            if (!(target instanceof Element)) {
                return false;
            }

            return Boolean(
                target.closest(
                    'button, a, input, select, textarea, label, .journal-mark, .journal-flags, [data-mark-trigger], [data-flag], [data-mark-menu], [data-mark-option], .journal-icon-btn'
                )
            );
        };

        wrap.addEventListener('mousedown', (event) => {
            if (event.button !== 0 || isInteractive(event.target)) {
                return;
            }

            isDragging = true;
            moved = false;
            startX = event.pageX;
            startScrollLeft = wrap.scrollLeft;
            wrap.classList.add('is-dragging');
            wrap.querySelectorAll('.is-col-hover').forEach((cell) => {
                cell.classList.remove('is-col-hover');
            });
            event.preventDefault();
        });

        window.addEventListener('mousemove', (event) => {
            if (!isDragging) {
                return;
            }

            const delta = event.pageX - startX;
            if (Math.abs(delta) > 3) {
                moved = true;
            }
            wrap.scrollLeft = startScrollLeft - delta;
        });

        const stopDragging = () => {
            if (!isDragging) {
                return;
            }

            isDragging = false;
            wrap.classList.remove('is-dragging');
        };

        window.addEventListener('mouseup', stopDragging);

        wrap.addEventListener('click', (event) => {
            if (!moved) {
                return;
            }
            if (isInteractive(event.target)) {
                return;
            }
            event.preventDefault();
            event.stopPropagation();
            moved = false;
        }, true);
    });

    const lessonModal = document.querySelector('[data-lesson-modal]');
    if (lessonModal) {
        const form = lessonModal.querySelector('[data-lesson-modal-form]');
        const titleNode = lessonModal.querySelector('[data-lesson-modal-title]');
        const actionInput = lessonModal.querySelector('[data-lesson-action]');
        const lessonIdInput = lessonModal.querySelector('[data-lesson-id]');
        const dateInput = lessonModal.querySelector('[data-lesson-date]');
        const topicSelect = lessonModal.querySelector('[data-lesson-topic]');
        const workTypeInput = lessonModal.querySelector('[data-lesson-work-type]');
        const hoursInput = lessonModal.querySelector('[data-lesson-hours]');
        const gradeTypeSelect = lessonModal.querySelector('[data-lesson-grade-type]');
        const noteInput = lessonModal.querySelector('[data-lesson-note]');
        const submitBtn = lessonModal.querySelector('[data-lesson-submit]');

        const openModal = (button) => {
            const mode = button.dataset.mode || 'add';
            const isEdit = mode === 'edit';

            if (titleNode) {
                titleNode.textContent = isEdit ? 'Редактировать дату' : 'Добавить дату';
            }
            if (actionInput) {
                actionInput.value = isEdit ? 'update_lesson' : 'add_lesson';
            }
            if (lessonIdInput) {
                lessonIdInput.value = button.dataset.lessonId || '';
            }
            if (dateInput) {
                dateInput.value = button.dataset.date || dateInput.value;
            }
            if (topicSelect) {
                const topicId = button.dataset.topicId || '';
                const selectedTopicId = topicId && topicId !== '0' ? topicId : '';

                Array.from(topicSelect.options).forEach((option) => {
                    if (!option.value) {
                        option.disabled = false;
                        return;
                    }

                    const completed = option.dataset.completed === '1';
                    const independent = option.dataset.independent === '1';
                    option.disabled = independent
                        || (completed && !(isEdit && option.value === selectedTopicId));
                });

                topicSelect.value = selectedTopicId;
                if (selectedTopicId && topicSelect.value !== selectedTopicId) {
                    topicSelect.value = '';
                }
            }
            if (workTypeInput) {
                workTypeInput.value = button.dataset.workType || '';
            }
            if (hoursInput) {
                hoursInput.value = button.dataset.hours || hoursInput.value || '6';
            }
            if (gradeTypeSelect) {
                gradeTypeSelect.value = button.dataset.gradeType || 'current';
            }
            if (noteInput) {
                noteInput.value = button.dataset.note || '';
            }
            if (submitBtn) {
                submitBtn.textContent = isEdit ? 'Сохранить' : 'Добавить';
            }

            lessonModal.hidden = false;
            document.body.classList.add('modal-open');
        };

        const closeModal = () => {
            lessonModal.hidden = true;
            document.body.classList.remove('modal-open');
        };

        document.querySelectorAll('[data-lesson-modal-open]').forEach((button) => {
            button.addEventListener('click', () => openModal(button));
        });

        lessonModal.querySelectorAll('[data-lesson-modal-close]').forEach((node) => {
            node.addEventListener('click', closeModal);
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !lessonModal.hidden) {
                closeModal();
            }
        });
    }

    const gradingSettings = document.querySelector('[data-grading-settings]');
    if (gradingSettings) {
        const systemSelect = gradingSettings.querySelector('[data-grading-system]');
        const brsBlock = gradingSettings.querySelector('[data-grading-brs]');
        const syncBrsVisibility = () => {
            if (!systemSelect || !brsBlock) {
                return;
            }
            brsBlock.hidden = systemSelect.value !== 'brs';
        };
        if (systemSelect) {
            systemSelect.addEventListener('change', syncBrsVisibility);
            syncBrsVisibility();
        }
    }

    document.querySelectorAll('[data-ktp-sortable]').forEach((ktpSortable) => {
        const statusSelector = ktpSortable.dataset.reorderStatus || '[data-ktp-reorder-status]';
        const statusNode = document.querySelector(statusSelector);
        const reorderUrl = ktpSortable.dataset.reorderUrl;
        const csrfToken = ktpSortable.dataset.csrf;
        const itemId = ktpSortable.dataset.itemId;
        let dragRow = null;
        let saveTimer = null;

        const setStatus = (text, isError = false) => {
            if (!statusNode) {
                return;
            }
            statusNode.hidden = !text;
            statusNode.textContent = text || '';
            statusNode.classList.toggle('ktp-reorder-status--error', isError);
            statusNode.classList.toggle('ktp-reorder-status--ok', Boolean(text) && !isError);
            statusNode.classList.toggle('alert', isError);
            statusNode.classList.toggle('alert--error', isError);
            if (text && !isError) {
                window.clearTimeout(saveTimer);
                saveTimer = window.setTimeout(() => {
                    statusNode.hidden = true;
                    statusNode.textContent = '';
                    statusNode.classList.remove('ktp-reorder-status--ok');
                }, 1800);
            }
        };

        const refreshNumbers = () => {
            if (ktpSortable.querySelector('[data-ktp-row]')) {
                let num = 0;
                ktpSortable.querySelectorAll('[data-ktp-row]').forEach((row) => {
                    const numCell = row.querySelector('[data-ktp-num], .ktp-col-num');
                    if (!numCell) {
                        return;
                    }
                    if (row.classList.contains('ktp-row--semester-marker')) {
                        numCell.textContent = '';
                        return;
                    }
                    num += 1;
                    numCell.textContent = String(num);
                });
                return;
            }

            let num = 0;
            Array.from(ktpSortable.querySelectorAll('[data-ktp-num]')).forEach((cell) => {
                num += 1;
                cell.textContent = String(num);
            });
        };

        const collectOrder = () => Array.from(ktpSortable.querySelectorAll(':scope > tr[data-topic-id]'))
            .map((row) => row.dataset.topicId)
            .filter((id) => id && id !== '0');

        const saveOrder = () => {
            const formData = new FormData();
            formData.append('csrf_token', csrfToken);
            formData.append('item_id', itemId);
            formData.append('order', JSON.stringify(collectOrder()));

            setStatus('Сохранение порядка…');

            fetch(reorderUrl, {
                method: 'POST',
                body: formData,
                credentials: 'same-origin',
            })
                .then((response) => response.json())
                .then((data) => {
                    if (!data.success) {
                        throw new Error(data.error || 'Не удалось сохранить порядок.');
                    }
                    // После drag DOM уже в нужном порядке — всегда пересчитываем сводку из него,
                    // чтобы ответ сервера не затирал корректное распределение на мгновение.
                    document.dispatchEvent(new CustomEvent('ktp-rows-changed'));
                    setStatus('Порядок сохранён');
                })
                .catch((error) => {
                    setStatus(error.message || 'Ошибка сохранения порядка.', true);
                });
        };

        const bindSortableRow = (row) => {
            if (row.dataset.sortableBound === '1') {
                return;
            }
            row.dataset.sortableBound = '1';

            const handle = row.querySelector('.ktp-drag-handle');

            if (handle) {
                handle.addEventListener('mousedown', () => {
                    row.setAttribute('draggable', 'true');
                });
                handle.addEventListener('mouseup', () => {
                    row.setAttribute('draggable', 'false');
                });
            }

            row.setAttribute('draggable', 'false');

            row.addEventListener('dragstart', (event) => {
                if (row.getAttribute('draggable') !== 'true') {
                    event.preventDefault();
                    return;
                }

                dragRow = row;
                row.classList.add('ktp-sortable-row--dragging');
                ktpSortable.classList.add('ktp-sortable--active');
                if (event.dataTransfer) {
                    event.dataTransfer.effectAllowed = 'move';
                    event.dataTransfer.setData('text/plain', row.dataset.topicId || '');
                }
            });

            row.addEventListener('dragend', () => {
                row.classList.remove('ktp-sortable-row--dragging');
                ktpSortable.classList.remove('ktp-sortable--active');
                ktpSortable.querySelectorAll('.ktp-sortable-row--over').forEach((item) => {
                    item.classList.remove('ktp-sortable-row--over');
                });
                row.setAttribute('draggable', 'false');
                dragRow = null;
                refreshNumbers();
                // Сразу пересчитываем сводку по текущему DOM.
                document.dispatchEvent(new CustomEvent('ktp-rows-changed'));
                saveOrder();
            });

            row.addEventListener('dragover', (event) => {
                event.preventDefault();
                if (!dragRow || dragRow === row) {
                    return;
                }

                const bounds = row.getBoundingClientRect();
                const before = event.clientY < bounds.top + bounds.height / 2;
                ktpSortable.querySelectorAll('.ktp-sortable-row--over').forEach((item) => {
                    item.classList.remove('ktp-sortable-row--over');
                });
                row.classList.add('ktp-sortable-row--over');

                if (before) {
                    ktpSortable.insertBefore(dragRow, row);
                } else {
                    ktpSortable.insertBefore(dragRow, row.nextSibling);
                }
            });

            row.addEventListener('drop', (event) => {
                event.preventDefault();
            });
        };

        ktpSortable.querySelectorAll('.ktp-sortable-row').forEach(bindSortableRow);

        ktpSortable.addEventListener('ktp-sortable-bind', (event) => {
            const row = event.detail?.row;
            if (row instanceof HTMLElement) {
                bindSortableRow(row);
            }
        });
    });

    document.querySelectorAll('[data-ktp-competency-block]').forEach((block) => {
        const updateCompetencySelected = () => {
            const okNode = block.querySelector('[data-ktp-selected-ok]');
            const pkNode = block.querySelector('[data-ktp-selected-pk]');
            const collectLabels = (selector) => Array.from(block.querySelectorAll(selector))
                .filter((input) => input.checked)
                .map((input) => input.dataset.competencyLabel || input.value);
            const sortLabels = (labels) => labels.sort((left, right) => {
                const leftNum = parseInt(String(left).replace(/\D/g, ''), 10) || 0;
                const rightNum = parseInt(String(right).replace(/\D/g, ''), 10) || 0;
                return leftNum - rightNum;
            });

            if (okNode) {
                const okLabels = sortLabels(collectLabels('input[name="ok_codes[]"]'));
                okNode.textContent = okLabels.length > 0 ? okLabels.join(', ') : '—';
            }
            if (pkNode) {
                const pkLabels = sortLabels(collectLabels('input[name="pk_codes[]"]'));
                pkNode.textContent = pkLabels.length > 0 ? pkLabels.join(', ') : '—';
            }
        };

        block.addEventListener('change', (event) => {
            if (event.target.matches('input[name="ok_codes[]"], input[name="pk_codes[]"]')) {
                updateCompetencySelected();
            }
        });
        updateCompetencySelected();
    });

    const ktpTopicForm = document.querySelector('[data-ktp-topic-form]');
    const supportsKtpOrientation = (type) => type === 'lecture' || type === 'practice';

    const syncKtpOrientationFields = (root) => {
        if (!root || root.dataset.ktpProfessionality !== '1') {
            return;
        }
        const typeSelect = root.querySelector('[data-ktp-lesson-type], [data-ktp-edit-type]');
        const type = typeSelect ? typeSelect.value : 'lecture';
        root.querySelectorAll('[data-ktp-orientation-field]').forEach((field) => {
            field.hidden = !supportsKtpOrientation(type);
        });
    };

    if (ktpTopicForm) {
        const topicTypeSelect = ktpTopicForm.querySelector('[data-ktp-lesson-type]');
        syncKtpOrientationFields(ktpTopicForm);
        if (topicTypeSelect) {
            topicTypeSelect.addEventListener('change', () => syncKtpOrientationFields(ktpTopicForm));
        }
    }

    const ktpEditModal = document.querySelector('[data-ktp-edit-modal]');
    if (ktpEditModal) {
        const titleInput = ktpEditModal.querySelector('[data-ktp-edit-title]');
        const typeSelect = ktpEditModal.querySelector('[data-ktp-edit-type]');
        const hoursInput = ktpEditModal.querySelector('[data-ktp-edit-hours]');
        const orientationInput = ktpEditModal.querySelector('[data-ktp-edit-orientation]');
        const idInput = ktpEditModal.querySelector('[data-ktp-edit-id]');
        const deadlineInput = ktpEditModal.querySelector('[data-ktp-edit-deadline]');
        const controlSelect = ktpEditModal.querySelector('[data-ktp-edit-control]');
        const competencyBlock = ktpEditModal.querySelector('[data-ktp-competency-block]');

        const setCompetencyCheckboxes = (rawValue, selector) => {
            if (!competencyBlock) {
                return;
            }
            const values = String(rawValue || '')
                .split(',')
                .map((item) => item.trim())
                .filter(Boolean);
            competencyBlock.querySelectorAll(selector).forEach((input) => {
                input.checked = values.includes(input.value);
            });
            const trigger = competencyBlock.querySelector('input[name="ok_codes[]"], input[name="pk_codes[]"]');
            if (trigger) {
                trigger.dispatchEvent(new Event('change', { bubbles: true }));
            }
        };

        const attestationLabels = {
            diff_credit: 'Промежуточная аттестация. Дифференцированный зачёт',
            credit: 'Промежуточная аттестация. Зачёт',
            exam: 'Промежуточная аттестация. Экзамен',
            control: 'Промежуточная аттестация. Контрольная работа',
        };

        const syncAttestationTitle = () => {
            if (!typeSelect || !titleInput) {
                return;
            }
            const value = typeSelect.value;
            if (attestationLabels[value]) {
                titleInput.value = attestationLabels[value];
                titleInput.readOnly = true;
            } else {
                titleInput.readOnly = false;
            }
        };

        const openKtpEdit = (button) => {
            if (idInput) {
                idInput.value = button.dataset.topicId || '';
            }
            if (titleInput) {
                titleInput.value = button.dataset.title || '';
            }
            if (typeSelect) {
                typeSelect.value = button.dataset.lessonType || 'lecture';
            }
            if (hoursInput) {
                hoursInput.value = button.dataset.hours || '1';
            }
            if (orientationInput) {
                orientationInput.value = button.dataset.orientationHours || '0';
            }
            if (deadlineInput) {
                deadlineInput.value = button.dataset.deadline || '';
            }
            setCompetencyCheckboxes(button.dataset.okCodes || '', 'input[name="ok_codes[]"]');
            setCompetencyCheckboxes(button.dataset.pkCodes || '', 'input[name="pk_codes[]"]');
            if (controlSelect) {
                controlSelect.value = button.dataset.controlForm || '';
            }
            syncAttestationTitle();
            syncKtpOrientationFields(ktpEditModal);
            if (titleInput && attestationLabels[typeSelect.value]) {
                titleInput.value = attestationLabels[typeSelect.value];
            }
            ktpEditModal.hidden = false;
            document.body.classList.add('modal-open');
            if (titleInput && !titleInput.readOnly) {
                titleInput.focus();
            }
        };

        const closeKtpEdit = () => {
            ktpEditModal.hidden = true;
            document.body.classList.remove('modal-open');
        };

        if (typeSelect) {
            typeSelect.addEventListener('change', () => {
                syncAttestationTitle();
                syncKtpOrientationFields(ktpEditModal);
            });
        }

        document.querySelectorAll('[data-ktp-edit-open]').forEach((button) => {
            button.addEventListener('click', () => openKtpEdit(button));
        });

        ktpEditModal.querySelectorAll('[data-ktp-edit-close]').forEach((node) => {
            node.addEventListener('click', closeKtpEdit);
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !ktpEditModal.hidden) {
                closeKtpEdit();
            }
        });
    }

    const ktpRowsEditor = document.querySelector('[data-ktp-rows-editor]');
    if (ktpRowsEditor) {
        const body = ktpRowsEditor.querySelector('[data-ktp-rows-body]');
        const statusNode = document.querySelector('[data-ktp-rows-status]');
        const template = document.getElementById('ktp-rows-row-template');
        const actionUrl = ktpRowsEditor.dataset.actionUrl;
        const csrfToken = ktpRowsEditor.dataset.csrf;
        const itemId = ktpRowsEditor.dataset.itemId;
        const attestationTitles = {
            diff_credit: 'Промежуточная аттестация. Дифференцированный зачёт',
            credit: 'Промежуточная аттестация. Зачёт',
            exam: 'Промежуточная аттестация. Экзамен',
            control: 'Промежуточная аттестация. Контрольная работа',
        };
        let activeRow = body ? body.querySelector('[data-ktp-row]:last-child') : null;
        let statusTimer = null;
        const saveTimers = new WeakMap();

        const setStatus = (text, isError) => {
            if (!statusNode) {
                return;
            }
            statusNode.hidden = !text;
            statusNode.textContent = text || '';
            statusNode.classList.toggle('alert', !!isError);
            statusNode.classList.toggle('alert--error', !!isError);
            window.clearTimeout(statusTimer);
            if (text && !isError) {
                statusTimer = window.setTimeout(() => {
                    statusNode.hidden = true;
                    statusNode.textContent = '';
                }, 1800);
            }
        };

        const isAttestationType = (type) => Object.prototype.hasOwnProperty.call(attestationTitles, type);

        const formatSummaryNumber = (value) => {
            const num = Number(value);
            if (!Number.isFinite(num)) {
                return '0';
            }
            return String(num).replace(/\.0$/, '');
        };

        const setWorkloadCell = (workloadTable, rowKey, columnType, semesterIndex, text) => {
            let selector;
            if (columnType === 'course') {
                selector = '[data-ktp-workload-course="' + rowKey + '"]';
            } else {
                selector = '[data-ktp-workload-row="' + rowKey + '"][data-ktp-workload-sem="' + semesterIndex + '"]';
            }
            const cell = workloadTable.querySelector(selector);
            if (cell) {
                cell.textContent = text;
            }
        };

        const applyWorkloadPayload = (payload) => {
            const workloadTable = document.querySelector('[data-ktp-workload-table]');
            if (!workloadTable || !payload || !payload.rows) {
                return false;
            }

            const slots = Array.isArray(payload.semester_slots) ? payload.semester_slots : [];
            workloadTable.dataset.semesterSlots = slots.join(',');
            workloadTable.dataset.splitSemesters = payload.split_semesters ? '1' : '0';
            if (typeof payload.professionality === 'boolean') {
                workloadTable.dataset.professionality = payload.professionality ? '1' : '0';
            }

            Object.keys(payload.rows).forEach((rowKey) => {
                const rowData = payload.rows[rowKey] || {};
                setWorkloadCell(workloadTable, rowKey, 'course', 0, rowData.course || '—');
                const semesters = rowData.semesters || {};
                for (let semester = 1; semester <= 8; semester += 1) {
                    const value = semesters[String(semester)] || semesters[semester] || '—';
                    setWorkloadCell(workloadTable, rowKey, 'sem', semester, value);
                }
            });

            return true;
        };
        window.applyKtpWorkloadPayload = applyWorkloadPayload;

        const updateSummaryTable = () => {
            const workloadTable = document.querySelector('[data-ktp-workload-table]');
            if (!body || !workloadTable) {
                return;
            }

            const isProfessionality = workloadTable.dataset.professionality === '1';
            let semesterSlots = (workloadTable.dataset.semesterSlots || '')
                .split(',')
                .map((value) => Number(value))
                .filter((value) => Number.isFinite(value) && value > 0);

            const hasSemester2Marker = Array.from(
                body.querySelectorAll('.ktp-row--semester-marker')
            ).some((row) => {
                const markerType = row.getAttribute('data-lesson-type') || row.dataset.lessonType || '';
                if (markerType === 'semester_2') {
                    return true;
                }
                const text = (row.textContent || '').toLowerCase().replace(/\s+/g, ' ');
                return text.indexOf('2 семестр') !== -1;
            });
            let splitSemesters = workloadTable.dataset.splitSemesters === '1' || hasSemester2Marker;

            if (splitSemesters && semesterSlots.length < 2 && semesterSlots.length === 1) {
                const firstSlot = semesterSlots[0];
                const pairSlot = firstSlot % 2 === 1 ? firstSlot + 1 : firstSlot - 1;
                if (pairSlot >= 1 && pairSlot <= 8) {
                    semesterSlots = firstSlot % 2 === 1
                        ? [firstSlot, pairSlot]
                        : [pairSlot, firstSlot];
                    workloadTable.dataset.semesterSlots = semesterSlots.join(',');
                    workloadTable.dataset.splitSemesters = '1';
                }
            }

            const createBucket = () => ({
                lecture: { hours: 0, orient: 0 },
                practice: { hours: 0, orient: 0 },
                independent: { hours: 0, orient: 0 },
                attestation: { hours: 0, orient: 0 },
                attestationForms: [],
            });

            const firstBucket = createBucket();
            const secondBucket = createBucket();
            const attestationFormShort = {
                exam: 'Э',
                credit: 'З',
                diff_credit: 'ДЗ',
                control: 'КР',
            };

            const addToBucket = (bucket, lessonType, hours, orient) => {
                if (lessonType === 'lecture') {
                    bucket.lecture.hours += hours;
                    bucket.lecture.orient += orient;
                } else if (lessonType === 'practice') {
                    bucket.practice.hours += hours;
                    bucket.practice.orient += orient;
                } else if (lessonType === 'independent') {
                    bucket.independent.hours += hours;
                    bucket.independent.orient += orient;
                } else if (isAttestationType(lessonType)) {
                    bucket.attestation.hours += hours;
                    bucket.attestation.orient += orient;
                    const short = attestationFormShort[lessonType] || '';
                    if (short && hours > 0) {
                        bucket.attestationForms.push(short + ' (' + formatSummaryNumber(hours) + ' ч.)');
                    }
                }
            };

            let currentHalf = 1;
            body.querySelectorAll('[data-ktp-row]').forEach((row) => {
                if (row.classList.contains('ktp-row--semester-marker')) {
                    let markerType = row.getAttribute('data-lesson-type') || row.dataset.lessonType || '';
                    if (!markerType) {
                        const text = (row.textContent || '').toLowerCase().replace(/\s+/g, ' ');
                        if (text.indexOf('1 семестр') !== -1) {
                            markerType = 'semester_1';
                        } else if (text.indexOf('2 семестр') !== -1) {
                            markerType = 'semester_2';
                        }
                    }
                    if (markerType === 'semester_1') {
                        currentHalf = 1;
                        row.setAttribute('data-lesson-type', 'semester_1');
                    } else if (markerType === 'semester_2') {
                        currentHalf = 2;
                        row.setAttribute('data-lesson-type', 'semester_2');
                    }
                    return;
                }

                const typeSelect = row.querySelector('[data-ktp-field="lesson_type"]');
                const hoursInput = row.querySelector('[data-ktp-field="hours"]');
                const orientationInput = row.querySelector('[data-ktp-field="orientation_hours"]');
                const lessonType = typeSelect ? typeSelect.value : 'lecture';
                const hours = Number(hoursInput ? hoursInput.value : 0) || 0;
                const orient = Number(orientationInput ? orientationInput.value : 0) || 0;
                const bucket = splitSemesters && currentHalf === 2 ? secondBucket : firstBucket;

                addToBucket(bucket, lessonType, hours, orient);
            });

            const mergeBuckets = (...buckets) => {
                const merged = createBucket();
                buckets.forEach((bucket) => {
                    ['lecture', 'practice', 'independent', 'attestation'].forEach((key) => {
                        merged[key].hours += bucket[key].hours;
                        merged[key].orient += bucket[key].orient;
                    });
                    merged.attestationForms = merged.attestationForms.concat(bucket.attestationForms);
                });
                return merged;
            };

            const semesterBuckets = {};
            if (splitSemesters && semesterSlots.length >= 2) {
                semesterBuckets[semesterSlots[0]] = firstBucket;
                semesterBuckets[semesterSlots[1]] = secondBucket;
            } else if (semesterSlots.length > 0) {
                semesterBuckets[semesterSlots[0]] = mergeBuckets(firstBucket, secondBucket);
            }

            const totalBucket = mergeBuckets(firstBucket, secondBucket);

            const teacherMetrics = (bucket) => ({
                hours: bucket.lecture.hours + bucket.practice.hours + bucket.attestation.hours,
                orient: bucket.lecture.orient + bucket.practice.orient + bucket.attestation.orient,
            });

            const opHours = (bucket) => (
                bucket.lecture.hours
                + bucket.practice.hours
                + bucket.independent.hours
                + bucket.attestation.hours
            );

            const formatTotalOnly = (hours) => (hours > 0 ? formatSummaryNumber(hours) : '—');
            const formatPair = (hours, orient) => {
                if (hours <= 0 && orient <= 0) {
                    return '—';
                }
                const total = formatSummaryNumber(hours);
                if (!isProfessionality) {
                    return total;
                }
                return total + '/' + formatSummaryNumber(orient);
            };

            const buildSemesterDisplays = (getMetrics, formatValue) => {
                const displays = {};
                Object.keys(semesterBuckets).forEach((semesterKey) => {
                    const semesterIndex = Number(semesterKey);
                    const bucket = semesterBuckets[semesterIndex];
                    displays[semesterIndex] = formatValue(getMetrics(bucket));
                });
                return displays;
            };

            const updateWorkloadRow = (rowKey, totalDisplay, getMetrics, formatValue) => {
                const semesterDisplays = buildSemesterDisplays(getMetrics, formatValue);
                setWorkloadCell(workloadTable, rowKey, 'course', 0, totalDisplay);
                for (let semester = 1; semester <= 8; semester += 1) {
                    const value = Object.prototype.hasOwnProperty.call(semesterDisplays, semester)
                        ? semesterDisplays[semester]
                        : '—';
                    setWorkloadCell(workloadTable, rowKey, 'sem', semester, value);
                }
            };

            updateWorkloadRow(
                'op_volume',
                formatTotalOnly(opHours(totalBucket)),
                opHours,
                formatTotalOnly
            );
            updateWorkloadRow(
                'with_teacher',
                formatPair(teacherMetrics(totalBucket).hours, teacherMetrics(totalBucket).orient),
                teacherMetrics,
                (metrics) => formatPair(metrics.hours, metrics.orient)
            );
            updateWorkloadRow(
                'lectures',
                formatPair(totalBucket.lecture.hours, totalBucket.lecture.orient),
                (bucket) => bucket.lecture,
                (metrics) => formatPair(metrics.hours, metrics.orient)
            );
            updateWorkloadRow(
                'practice',
                formatPair(totalBucket.practice.hours, totalBucket.practice.orient),
                (bucket) => bucket.practice,
                (metrics) => formatPair(metrics.hours, metrics.orient)
            );
            updateWorkloadRow('consultations', '—', () => ({ hours: 0, orient: 0 }), () => '—');
            updateWorkloadRow(
                'independent',
                formatPair(totalBucket.independent.hours, totalBucket.independent.orient),
                (bucket) => bucket.independent,
                (metrics) => formatPair(metrics.hours, metrics.orient)
            );
            updateWorkloadRow(
                'attestation',
                formatPair(totalBucket.attestation.hours, totalBucket.attestation.orient),
                (bucket) => bucket.attestation,
                (metrics) => formatPair(metrics.hours, metrics.orient)
            );

            const totalForms = totalBucket.attestationForms.length > 0
                ? totalBucket.attestationForms.join(', ')
                : '—';
            const formDisplays = buildSemesterDisplays(
                (bucket) => bucket.attestationForms,
                (forms) => (forms.length > 0 ? forms.join(', ') : '—')
            );
            setWorkloadCell(workloadTable, 'attestation_forms', 'course', 0, totalForms);
            for (let semester = 1; semester <= 8; semester += 1) {
                const value = Object.prototype.hasOwnProperty.call(formDisplays, semester)
                    ? formDisplays[semester]
                    : '—';
                setWorkloadCell(workloadTable, 'attestation_forms', 'sem', semester, value);
            }
        };

        const renumberRows = () => {
            if (!body) {
                return;
            }
            let num = 0;
            body.querySelectorAll('[data-ktp-row]').forEach((row) => {
                const typeSelect = row.querySelector('[data-ktp-field="lesson_type"]');
                const numCell = row.querySelector('[data-ktp-num], .ktp-col-num');
                if (!numCell) {
                    return;
                }
                if (row.classList.contains('ktp-row--semester-marker')) {
                    numCell.textContent = '';
                    return;
                }
                num += 1;
                numCell.textContent = String(num);
            });
            updateSummaryTable();
        };

        const updateCompSummary = (row) => {
            const summary = row.querySelector('[data-ktp-comp-summary]');
            if (!summary) {
                return;
            }
            const ok = Array.from(row.querySelectorAll('[data-ktp-field="ok"]:checked'))
                .map((input) => {
                    const label = input.closest('label');
                    const text = label ? label.querySelector('span') : null;
                    return text ? text.textContent.trim() : input.value;
                });
            const pk = Array.from(row.querySelectorAll('[data-ktp-field="pk"]:checked'))
                .map((input) => {
                    const label = input.closest('label');
                    const text = label ? label.querySelector('span') : null;
                    return text ? text.textContent.trim() : input.value;
                });
            const parts = [];
            if (ok.length) {
                parts.push('ОК: ' + ok.join(', '));
            }
            if (pk.length) {
                parts.push('ПК: ' + pk.join(', '));
            }
            summary.textContent = parts.length ? parts.join('; ') : '—';
        };

        let ktpCompClipboard = null;

        const getCompCodesFromRow = (row) => ({
            ok: Array.from(row.querySelectorAll('[data-ktp-field="ok"]:checked')).map((input) => input.value),
            pk: Array.from(row.querySelectorAll('[data-ktp-field="pk"]:checked')).map((input) => input.value),
        });

        const updateCompPasteButtons = () => {
            const hasClipboard = ktpCompClipboard !== null;
            ktpRowsEditor.querySelectorAll('[data-ktp-comp-paste], [data-ktp-comp-paste-down]').forEach((button) => {
                button.disabled = !hasClipboard;
            });
        };

        const applyCompCodesToRow = (row, clipboard) => {
            if (!clipboard || row.classList.contains('ktp-row--semester-marker')) {
                return false;
            }
            const okSet = new Set(clipboard.ok);
            const pkSet = new Set(clipboard.pk);
            row.querySelectorAll('[data-ktp-field="ok"]').forEach((input) => {
                input.checked = okSet.has(input.value);
            });
            row.querySelectorAll('[data-ktp-field="pk"]').forEach((input) => {
                input.checked = pkSet.has(input.value);
            });
            updateCompSummary(row);
            saveRow(row, true);
            return true;
        };

        const copyCompFromRow = (row) => {
            if (row.classList.contains('ktp-row--semester-marker')) {
                return;
            }
            ktpCompClipboard = getCompCodesFromRow(row);
            updateCompPasteButtons();
            setStatus('ОК/ПК скопированы');
        };

        const pasteCompToRowsBelow = (row) => {
            if (!ktpCompClipboard) {
                return 0;
            }
            let count = 0;
            let belowCurrent = false;
            body.querySelectorAll('[data-ktp-row]').forEach((targetRow) => {
                if (targetRow === row) {
                    belowCurrent = true;
                    return;
                }
                if (belowCurrent && applyCompCodesToRow(targetRow, ktpCompClipboard)) {
                    count += 1;
                }
            });
            return count;
        };

        ktpRowsEditor.addEventListener('click', (event) => {
            const copyBtn = event.target.closest('[data-ktp-comp-copy]');
            const pasteBtn = event.target.closest('[data-ktp-comp-paste]');
            const pasteDownBtn = event.target.closest('[data-ktp-comp-paste-down]');
            if (!copyBtn && !pasteBtn && !pasteDownBtn) {
                return;
            }

            event.preventDefault();
            event.stopPropagation();

            const row = event.target.closest('[data-ktp-row]');
            if (!row) {
                return;
            }

            if (copyBtn) {
                copyCompFromRow(row);
                return;
            }

            if (!ktpCompClipboard) {
                return;
            }

            if (pasteBtn) {
                if (applyCompCodesToRow(row, ktpCompClipboard)) {
                    setStatus('ОК/ПК вставлены');
                }
                return;
            }

            if (pasteDownBtn) {
                const count = pasteCompToRowsBelow(row);
                if (count > 0) {
                    setStatus('ОК/ПК вставлены в ' + count + ' ' + (count === 1 ? 'строку' : (count < 5 ? 'строки' : 'строк')) + ' ниже');
                } else {
                    setStatus('Нет строк ниже для вставки', true);
                }
            }
        });

        ktpRowsEditor.addEventListener('keydown', (event) => {
            if (!(event.ctrlKey || event.metaKey) || !event.shiftKey) {
                return;
            }
            const row = event.target.closest('[data-ktp-row]');
            if (!row || !ktpRowsEditor.contains(row)) {
                return;
            }
            const key = event.key.toLowerCase();
            if (key === 'c') {
                event.preventDefault();
                copyCompFromRow(row);
            } else if (key === 'v' && ktpCompClipboard) {
                event.preventDefault();
                if (event.altKey) {
                    const count = pasteCompToRowsBelow(row);
                    if (count > 0) {
                        setStatus('ОК/ПК вставлены в ' + count + ' строк ниже');
                    }
                } else if (applyCompCodesToRow(row, ktpCompClipboard)) {
                    setStatus('ОК/ПК вставлены');
                }
            }
        });

        ktpRowsEditor.addEventListener('click', (event) => {
            if (event.target.closest('[data-ktp-comp-copy], [data-ktp-comp-paste], [data-ktp-comp-paste-down]')) {
                return;
            }
            ktpRowsEditor.querySelectorAll('details[data-ktp-comp-picker][open]').forEach((picker) => {
                if (!picker.contains(event.target)) {
                    picker.open = false;
                }
            });
        });

        const getTitleText = (cell) => (cell ? (cell.textContent || '').replace(/\u00a0/g, ' ').trim() : '');

        const setTitleText = (cell, text) => {
            if (!cell) {
                return;
            }
            cell.textContent = text || '';
        };

        const syncRowTypeUi = (row) => {
            const typeSelect = row.querySelector('[data-ktp-field="lesson_type"]');
            const titleCell = row.querySelector('[data-ktp-field="title"]');
            const orientationInput = row.querySelector('[data-ktp-orientation-input]');
            const orientationSep = row.querySelector('[data-ktp-orientation-sep]');
            if (!typeSelect) {
                return;
            }
            const type = typeSelect.value;
            if (titleCell) {
                if (isAttestationType(type)) {
                    setTitleText(titleCell, attestationTitles[type] || getTitleText(titleCell));
                    titleCell.contentEditable = 'false';
                } else {
                    titleCell.contentEditable = 'true';
                }
            }
            if (orientationInput) {
                const show = type === 'lecture' || type === 'practice';
                orientationInput.hidden = !show;
                if (orientationSep) {
                    orientationSep.hidden = !show;
                }
                if (!show) {
                    orientationInput.value = '0';
                }
            }
        };

        const collectRowPayload = (row) => {
            const formData = new FormData();
            formData.append('csrf_token', csrfToken);
            formData.append('item_id', itemId);
            formData.append('action', 'save');
            formData.append('topic_id', row.dataset.topicId || '0');
            formData.append('ktp_title', getTitleText(row.querySelector('[data-ktp-field="title"]')));
            formData.append('ktp_lesson_type', (row.querySelector('[data-ktp-field="lesson_type"]') || {}).value || 'lecture');
            formData.append('ktp_hours', (row.querySelector('[data-ktp-field="hours"]') || {}).value || '1');
            const orientation = row.querySelector('[data-ktp-field="orientation_hours"]');
            formData.append('ktp_orientation_hours', orientation ? orientation.value : '0');
            formData.append('ktp_deadline', (row.querySelector('[data-ktp-field="deadline"]') || {}).value || '');
            formData.append('ktp_control_form', (row.querySelector('[data-ktp-field="control_form"]') || {}).value || '');
            row.querySelectorAll('[data-ktp-field="ok"]:checked').forEach((input) => {
                formData.append('ok_codes[]', input.value);
            });
            row.querySelectorAll('[data-ktp-field="pk"]:checked').forEach((input) => {
                formData.append('pk_codes[]', input.value);
            });
            return formData;
        };

        const fillRowFromTopic = (row, topic) => {
            row.dataset.topicId = String(topic.id || 0);
            const titleCell = row.querySelector('[data-ktp-field="title"]');
            const typeSelect = row.querySelector('[data-ktp-field="lesson_type"]');
            const hoursInput = row.querySelector('[data-ktp-field="hours"]');
            const orientationInput = row.querySelector('[data-ktp-field="orientation_hours"]');
            const deadlineInput = row.querySelector('[data-ktp-field="deadline"]');
            const controlSelect = row.querySelector('[data-ktp-field="control_form"]');

            if (titleCell) {
                setTitleText(titleCell, topic.title || '');
            }
            if (typeSelect) {
                typeSelect.value = topic.lesson_type || 'lecture';
            }
            if (hoursInput) {
                hoursInput.value = String(topic.hours || 1).replace(/\.0$/, '');
            }
            if (orientationInput) {
                orientationInput.value = String(topic.orientation_hours || 0).replace(/\.0$/, '');
            }
            if (deadlineInput) {
                deadlineInput.value = topic.deadline_date || '';
            }
            if (controlSelect) {
                controlSelect.value = topic.control_form || '';
            }

            const okSet = new Set(String(topic.ok_codes || '').split(',').map((v) => v.trim()).filter(Boolean));
            const pkSet = new Set(String(topic.pk_codes || '').split(',').map((v) => v.trim()).filter(Boolean));
            row.querySelectorAll('[data-ktp-field="ok"]').forEach((input) => {
                input.checked = okSet.has(input.value);
            });
            row.querySelectorAll('[data-ktp-field="pk"]').forEach((input) => {
                input.checked = pkSet.has(input.value);
            });

            syncRowTypeUi(row);
            updateCompSummary(row);
        };

        const createRowFromTopic = (topic) => {
            if (!template || !template.content) {
                return null;
            }
            if (topic.is_semester_marker) {
                const tr = document.createElement('tr');
                tr.className = 'ktp-rows-row ktp-sortable-row ktp-row--semester-marker';
                tr.dataset.topicId = String(topic.id || 0);
                tr.dataset.lessonType = topic.lesson_type || 'semester_2';
                const title = topic.type_label || topic.title || 'Семестр';
                tr.innerHTML = ''
                    + '<td class="ktp-col-handle"><span class="ktp-drag-handle" title="Перетащить" aria-hidden="true">⋮⋮</span></td>'
                    + '<td class="ktp-col-num"></td>'
                    + '<td colspan="6"><strong>' + title.replace(/</g, '&lt;') + '</strong></td>'
                    + '<td class="table__actions">'
                    + '<button type="button" class="journal-icon-btn journal-icon-btn--danger" title="Удалить" data-ktp-row-delete>×</button>'
                    + '</td>';
                return tr;
            }
            const node = template.content.firstElementChild.cloneNode(true);
            fillRowFromTopic(node, topic);
            return node;
        };

        const postAction = (formData) => fetch(actionUrl, {
            method: 'POST',
            body: formData,
            credentials: 'same-origin',
        }).then((response) => response.json());

        const saveRow = (row, immediate) => {
            if (row.classList.contains('ktp-row--semester-marker')) {
                return;
            }
            const topicId = row.dataset.topicId;
            if (!topicId || topicId === '0') {
                return;
            }

            const run = () => {
                setStatus('Сохранение…');
                postAction(collectRowPayload(row))
                    .then((data) => {
                        if (!data.success) {
                            throw new Error(data.error || 'Не удалось сохранить строку.');
                        }
                        if (!applyWorkloadPayload(data.workload)) {
                            updateSummaryTable();
                        }
                        setStatus('Сохранено');
                    })
                    .catch((error) => {
                        setStatus(error.message || 'Ошибка сохранения.', true);
                    });
            };

            const existing = saveTimers.get(row);
            if (existing) {
                window.clearTimeout(existing);
            }
            if (immediate) {
                run();
                return;
            }
            saveTimers.set(row, window.setTimeout(run, 400));
        };

        const setActiveRow = (row) => {
            if (!row || !body.contains(row)) {
                return;
            }
            if (activeRow) {
                activeRow.classList.remove('ktp-rows-row--active');
            }
            activeRow = row;
            activeRow.classList.add('ktp-rows-row--active');
        };

        const bindRow = (row) => {
            row.addEventListener('focusin', () => setActiveRow(row));
            row.addEventListener('click', () => setActiveRow(row));

            row.querySelectorAll('input, select').forEach((field) => {
                const eventName = field.type === 'checkbox' || field.tagName === 'SELECT' || field.type === 'date'
                    ? 'change'
                    : 'input';
                field.addEventListener(eventName, () => {
                    if (field.dataset.ktpField === 'lesson_type') {
                        syncRowTypeUi(row);
                    }
                    if (field.dataset.ktpField === 'ok' || field.dataset.ktpField === 'pk') {
                        updateCompSummary(row);
                    }
                    updateSummaryTable();
                    saveRow(row, field.type === 'checkbox' || field.tagName === 'SELECT' || field.type === 'date');
                });
                if (eventName === 'input') {
                    field.addEventListener('change', () => saveRow(row, true));
                }
            });

            const titleCell = row.querySelector('[data-ktp-field="title"]');
            if (titleCell) {
                titleCell.addEventListener('input', () => saveRow(row, false));
                titleCell.addEventListener('blur', () => saveRow(row, true));
                titleCell.addEventListener('keydown', (event) => {
                    if (event.key === 'Enter') {
                        event.preventDefault();
                        document.execCommand('insertLineBreak');
                    }
                });
            }

            const deleteBtn = row.querySelector('[data-ktp-row-delete]');
            if (deleteBtn) {
                deleteBtn.addEventListener('click', () => {
                    if (!window.confirm('Удалить строку КТП?')) {
                        return;
                    }
                    const formData = new FormData();
                    formData.append('csrf_token', csrfToken);
                    formData.append('item_id', itemId);
                    formData.append('action', 'delete');
                    formData.append('topic_id', row.dataset.topicId || '0');
                    setStatus('Удаление…');
                    postAction(formData)
                        .then((data) => {
                            if (!data.success) {
                                throw new Error(data.error || 'Не удалось удалить строку.');
                            }
                            window.location.reload();
                        })
                        .catch((error) => {
                            setStatus(error.message || 'Ошибка удаления.', true);
                        });
                });
            }

            syncRowTypeUi(row);
            updateCompSummary(row);
        };

        body.querySelectorAll('[data-ktp-row]').forEach((row) => bindRow(row));
        renumberRows();

        document.addEventListener('ktp-rows-changed', updateSummaryTable);
        document.addEventListener('ktp-workload-updated', (event) => {
            const payload = event.detail && event.detail.workload;
            if (!applyWorkloadPayload(payload)) {
                updateSummaryTable();
            }
        });

        const insertBtn = document.querySelector('[data-ktp-row-insert]');
        const copyBtn = document.querySelector('[data-ktp-row-copy]');

        if (insertBtn) {
            insertBtn.addEventListener('click', () => {
                const afterId = activeRow ? (activeRow.dataset.topicId || '0') : '0';
                const formData = new FormData();
                formData.append('csrf_token', csrfToken);
                formData.append('item_id', itemId);
                formData.append('action', 'insert');
                formData.append('after_topic_id', afterId);
                setStatus('Добавление строки…');
                postAction(formData)
                    .then((data) => {
                        if (!data.success || !data.topic) {
                            throw new Error(data.error || 'Не удалось вставить строку.');
                        }
                        const row = createRowFromTopic(data.topic);
                        if (!row) {
                            throw new Error('Не удалось создать строку.');
                        }
                        if (activeRow && activeRow.nextSibling) {
                            body.insertBefore(row, activeRow.nextSibling);
                        } else {
                            body.appendChild(row);
                        }
                        bindRow(row);
                        updateCompPasteButtons();
                        body.dispatchEvent(new CustomEvent('ktp-sortable-bind', { detail: { row } }));
                        setActiveRow(row);
                        renumberRows();
                        const titleCell = row.querySelector('[data-ktp-field="title"]');
                        if (titleCell && titleCell.isContentEditable) {
                            titleCell.focus();
                        }
                        setStatus('Строка добавлена');
                        if (!applyWorkloadPayload(data.workload)) {
                            updateSummaryTable();
                        }
                    })
                    .catch((error) => {
                        setStatus(error.message || 'Ошибка добавления.', true);
                    });
            });
        }

        document.querySelectorAll('[data-ktp-row-insert-marker]').forEach((markerBtn) => {
            markerBtn.addEventListener('click', () => {
                const semester = markerBtn.dataset.semester === '1' ? '1' : '2';
                const markerType = 'semester_' + semester;
                const afterId = activeRow ? (activeRow.dataset.topicId || '0') : '0';
                const formData = new FormData();
                formData.append('csrf_token', csrfToken);
                formData.append('item_id', itemId);
                formData.append('action', 'insert_marker');
                formData.append('marker_type', markerType);
                formData.append('after_topic_id', afterId);
                setStatus('Добавление разделителя…');
                postAction(formData)
                    .then((data) => {
                        if (!data.success || !data.topic) {
                            throw new Error(data.error || 'Не удалось вставить разделитель.');
                        }
                        const row = createRowFromTopic(data.topic);
                        if (!row) {
                            throw new Error('Не удалось создать строку разделителя.');
                        }
                        if (activeRow && activeRow.nextSibling) {
                            body.insertBefore(row, activeRow.nextSibling);
                        } else {
                            body.appendChild(row);
                        }
                        bindRow(row);
                        body.dispatchEvent(new CustomEvent('ktp-sortable-bind', { detail: { row } }));
                        setActiveRow(row);
                        renumberRows();
                        if (!applyWorkloadPayload(data.workload)) {
                            updateSummaryTable();
                        }
                        setStatus('Разделитель «' + semester + ' семестр» добавлен, часы пересчитаны');
                    })
                    .catch((error) => {
                        setStatus(error.message || 'Ошибка добавления разделителя.', true);
                    });
            });
        });

        if (copyBtn) {
            copyBtn.addEventListener('click', () => {
                const source = activeRow || body.querySelector('[data-ktp-row]:last-child');
                if (!source || source.classList.contains('ktp-row--semester-marker')) {
                    setStatus('Нет строки для копирования.', true);
                    return;
                }
                const formData = new FormData();
                formData.append('csrf_token', csrfToken);
                formData.append('item_id', itemId);
                formData.append('action', 'copy');
                formData.append('topic_id', source.dataset.topicId || '0');
                setStatus('Копирование…');
                postAction(formData)
                    .then((data) => {
                        if (!data.success || !data.topic) {
                            throw new Error(data.error || 'Не удалось скопировать строку.');
                        }
                        const row = createRowFromTopic(data.topic);
                        if (!row) {
                            throw new Error('Не удалось создать строку.');
                        }
                        if (source.nextSibling) {
                            body.insertBefore(row, source.nextSibling);
                        } else {
                            body.appendChild(row);
                        }
                        bindRow(row);
                        updateCompPasteButtons();
                        body.dispatchEvent(new CustomEvent('ktp-sortable-bind', { detail: { row } }));
                        setActiveRow(row);
                        renumberRows();
                        if (!applyWorkloadPayload(data.workload)) {
                            updateSummaryTable();
                        }
                        setStatus('Строка скопирована');
                    })
                    .catch((error) => {
                        setStatus(error.message || 'Ошибка копирования.', true);
                    });
            });
        }
    }

    document.querySelectorAll('table[data-col-resize]').forEach((table) => {
        const headCells = Array.from(table.querySelectorAll('thead th'));
        if (headCells.length < 2) {
            return;
        }

        const minWidth = 36;
        const persistOffset = Number(table.dataset.colResizePersistOffset || 0);
        const persistCols = Number(table.dataset.colResizePersistCols || 0) || headCells.length;
        const saveUrl = table.dataset.colResizeSaveUrl || '';
        const itemId = table.dataset.itemId || '';
        const csrfToken = table.dataset.csrf || '';
        const storageKey = [
            'col-resize',
            table.dataset.colResizeKey || 'table',
            itemId,
            String(headCells.length),
        ].join(':');
        let widthsReady = false;
        let saveServerTimer = null;

        const applyWidths = (widthsPx) => {
            const total = widthsPx.reduce((sum, value) => sum + value, 0);
            if (total <= 0) {
                return;
            }
            table.style.width = '100%';
            table.style.tableLayout = 'fixed';
            headCells.forEach((th, index) => {
                th.style.width = ((widthsPx[index] / total) * 100).toFixed(4) + '%';
            });
            widthsReady = true;
        };

        const applySavedPercentages = (saved) => {
            if (!Array.isArray(saved) || saved.length !== persistCols) {
                return false;
            }
            const numeric = saved.map((value) => Number(value));
            if (numeric.some((value) => !Number.isFinite(value) || value <= 0)) {
                return false;
            }
            const total = numeric.reduce((sum, value) => sum + value, 0);
            if (total <= 0) {
                return false;
            }
            const normalized = numeric.map((value) => (value / total) * 100);

            table.style.width = '100%';
            table.style.tableLayout = 'fixed';

            if (headCells.length > persistOffset + persistCols) {
                const tableWidth = table.getBoundingClientRect().width || 1;
                const actionCol = headCells[persistOffset + persistCols];
                const actionWidth = actionCol.getBoundingClientRect().width;
                const actionPct = (actionWidth / tableWidth) * 100;
                const contentPct = 100 - actionPct;
                headCells.forEach((th, index) => {
                    if (index >= persistOffset && index < persistOffset + persistCols) {
                        const savedIndex = index - persistOffset;
                        th.style.width = ((normalized[savedIndex] / 100) * contentPct).toFixed(4) + '%';
                    } else if (index === persistOffset + persistCols) {
                        th.style.width = actionPct.toFixed(4) + '%';
                    }
                });
            } else {
                headCells.forEach((th, index) => {
                    if (index < normalized.length) {
                        th.style.width = normalized[index].toFixed(4) + '%';
                    }
                });
            }

            widthsReady = true;
            return true;
        };

        const collectWidthsPx = () => headCells.map((th) => th.getBoundingClientRect().width);

        const getPersistCells = () => headCells.slice(persistOffset, persistOffset + persistCols);

        const getPersistPercentages = () => {
            const widths = getPersistCells().map((th) => th.getBoundingClientRect().width);
            const total = widths.reduce((sum, value) => sum + value, 0);
            if (total <= 0) {
                return null;
            }
            return widths.map((value) => (value / total) * 100);
        };

        const saveWidthsToServer = () => {
            if (!saveUrl || !itemId) {
                return;
            }
            const percentages = getPersistPercentages();
            if (!percentages) {
                return;
            }
            const formData = new FormData();
            formData.append('action', 'save_column_widths');
            formData.append('item_id', itemId);
            formData.append('column_widths', JSON.stringify(percentages));
            formData.append('csrf_token', csrfToken);
            fetch(saveUrl, { method: 'POST', body: formData }).catch(() => {});
        };

        const saveWidths = () => {
            try {
                const widths = collectWidthsPx();
                if (widths.some((value) => value <= 0)) {
                    return;
                }
                window.localStorage.setItem(storageKey, JSON.stringify(widths));
            } catch (error) {
                // ignore quota / private mode
            }
            if (saveUrl && itemId) {
                clearTimeout(saveServerTimer);
                saveServerTimer = setTimeout(saveWidthsToServer, 400);
            }
        };

        const restoreFromServer = () => {
            const raw = table.dataset.columnWidths;
            if (!raw) {
                return false;
            }
            try {
                return applySavedPercentages(JSON.parse(raw));
            } catch (error) {
                return false;
            }
        };

        const restoreFromLocalStorage = () => {
            try {
                const raw = window.localStorage.getItem(storageKey);
                if (!raw) {
                    return false;
                }
                const widths = JSON.parse(raw);
                if (!Array.isArray(widths) || widths.length !== headCells.length) {
                    return false;
                }
                const numeric = widths.map((value) => Number(value));
                if (numeric.some((value) => !Number.isFinite(value) || value <= 0)) {
                    return false;
                }
                applyWidths(numeric);
                return true;
            } catch (error) {
                return false;
            }
        };

        const lockCurrentWidths = () => {
            if (widthsReady) {
                return;
            }
            const widths = collectWidthsPx();
            if (widths.some((value) => value <= 0)) {
                return;
            }
            applyWidths(widths);
        };

        if (!restoreFromServer()) {
            if (restoreFromLocalStorage() && saveUrl && itemId) {
                saveWidthsToServer();
            }
        }

        headCells.forEach((th, index) => {
            if (index >= headCells.length - 1) {
                return;
            }

            const handle = document.createElement('span');
            handle.className = 'col-resize-handle';
            handle.title = 'Изменить ширину столбца';
            th.appendChild(handle);

            handle.addEventListener('mousedown', (event) => {
                event.preventDefault();
                event.stopPropagation();
                lockCurrentWidths();

                const leftTh = th;
                const rightTh = headCells[index + 1];
                const startX = event.clientX;
                const leftStart = leftTh.getBoundingClientRect().width;
                const rightStart = rightTh.getBoundingClientRect().width;
                const pairTotal = leftStart + rightStart;
                const tableWidth = table.getBoundingClientRect().width || 1;

                document.body.classList.add('is-col-resizing');

                const onMove = (moveEvent) => {
                    let leftWidth = leftStart + (moveEvent.clientX - startX);
                    leftWidth = Math.max(minWidth, Math.min(leftWidth, pairTotal - minWidth));
                    const rightWidth = pairTotal - leftWidth;
                    leftTh.style.width = ((leftWidth / tableWidth) * 100).toFixed(4) + '%';
                    rightTh.style.width = ((rightWidth / tableWidth) * 100).toFixed(4) + '%';
                };

                const onUp = () => {
                    document.body.classList.remove('is-col-resizing');
                    document.removeEventListener('mousemove', onMove);
                    document.removeEventListener('mouseup', onUp);
                    saveWidths();
                };

                document.addEventListener('mousemove', onMove);
                document.addEventListener('mouseup', onUp);
            });
        });
    });

    const profileView = document.querySelector('[data-profile-view]');
    const profileEdit = document.querySelector('[data-profile-edit]');
    if (profileView && profileEdit) {
        const openEdit = () => {
            profileView.hidden = true;
            profileEdit.hidden = false;
            const firstInput = profileEdit.querySelector('input, textarea, select');
            if (firstInput) {
                firstInput.focus();
            }
        };
        const closeEdit = () => {
            profileEdit.hidden = true;
            profileView.hidden = false;
        };

        document.querySelectorAll('[data-profile-edit-open]').forEach((button) => {
            button.addEventListener('click', openEdit);
        });
        document.querySelectorAll('[data-profile-edit-cancel]').forEach((button) => {
            button.addEventListener('click', (event) => {
                event.preventDefault();
                closeEdit();
            });
        });
    }

    const residenceSelect = document.querySelector('[data-student-residence]');
    const addressRegistered = document.querySelector('[data-student-address-registered]');
    const addressActual = document.querySelector('[data-student-address-actual]');
    const addressParts = document.querySelectorAll('[data-student-address-part]');

    const familyTypeSelect = document.querySelector('[data-family-type]');
    if (familyTypeSelect) {
        const syncParentFields = () => {
            const type = familyTypeSelect.value;
            document.querySelectorAll('[data-parent-field]').forEach((block) => {
                const parent = block.dataset.parentField;
                const hide = (type === 'no_father' && parent === 'father')
                    || (type === 'no_mother' && parent === 'mother');
                block.hidden = hide;
            });
        };

        familyTypeSelect.addEventListener('change', syncParentFields);
        syncParentFields();
    }

    const applySnilsMask = (value) => {
        const digits = String(value).replace(/\D/g, '').slice(0, 11);
        const part1 = digits.slice(0, 3);
        const part2 = digits.slice(3, 6);
        const part3 = digits.slice(6, 9);
        const part4 = digits.slice(9, 11);

        if (digits.length <= 3) return part1;
        if (digits.length <= 6) return part1 + '-' + part2;
        if (digits.length <= 9) return part1 + '-' + part2 + '-' + part3;
        return part1 + '-' + part2 + '-' + part3 + ' ' + part4;
    };

    document.querySelectorAll('input[data-snils-mask]').forEach((input) => {
        input.addEventListener('input', () => {
            const current = input.value || '';
            input.value = applySnilsMask(current);
        });
    });

    const normalizePhoneDigits = (value) => String(value).replace(/\D/g, '').slice(0, 11);

    const formatLoginPhone = (value) => {
        const digits = normalizePhoneDigits(value);
        if (digits === '') {
            return '';
        }

        if (digits.length === 11 && digits[0] === '8') {
            return '+7' + digits.slice(1);
        }

        if (digits.length === 11 && digits[0] === '7') {
            return '+' + digits;
        }

        if (digits.length === 10) {
            return digits[0] === '7' ? '+' + digits : '+7' + digits;
        }

        if (digits[0] === '8' && digits.length > 1) {
            return '+7' + digits.slice(1);
        }

        if (digits[0] === '7') {
            return '+' + digits;
        }

        return '+' + digits;
    };

    document.querySelectorAll('input[data-phone-login]').forEach((input) => {
        const applyPhoneMask = () => {
            input.value = formatLoginPhone(input.value);
        };

        input.addEventListener('input', applyPhoneMask);

        input.addEventListener('blur', applyPhoneMask);

        const form = input.closest('form');
        if (form) {
            form.addEventListener('submit', applyPhoneMask);
        }

        if (input.value.trim() !== '') {
            applyPhoneMask();
        }
    });

    const loginForm = document.querySelector('[data-login-form]');
    if (loginForm) {
        const phoneGroup = loginForm.querySelector('[data-login-phone-group]');
        const emailGroup = loginForm.querySelector('[data-login-email-group]');
        const phoneInput = loginForm.querySelector('[data-phone-login]');
        const emailInput = loginForm.querySelector('[data-login-email]');

        const syncLoginType = () => {
            const type = loginForm.querySelector('[data-login-type]:checked')?.value || 'phone';
            const isPhone = type === 'phone';

            if (phoneGroup) {
                phoneGroup.hidden = !isPhone;
            }
            if (emailGroup) {
                emailGroup.hidden = isPhone;
            }
            if (phoneInput) {
                phoneInput.required = isPhone;
            }
            if (emailInput) {
                emailInput.required = !isPhone;
            }
        };

        loginForm.querySelectorAll('[data-login-type]').forEach((input) => {
            input.addEventListener('change', syncLoginType);
        });

        syncLoginType();
    }

    const composeRegisteredAddress = () => {
        const region = document.getElementById('address_region');
        const district = document.getElementById('address_district');
        const locality = document.getElementById('address_locality');
        const street = document.getElementById('address_street');
        const house = document.getElementById('address_house');
        const parts = [];
        [region, district, locality, street].forEach((input) => {
            const value = input ? input.value.trim() : '';
            if (value !== '') {
                parts.push(value);
            }
        });
        const houseValue = house ? house.value.trim() : '';
        if (houseValue !== '') {
            parts.push(/^д\.?\s*/i.test(houseValue) ? houseValue : ('д. ' + houseValue));
        }
        return parts.join(', ');
    };

    const syncRegisteredAddress = () => {
        if (!addressRegistered) {
            return '';
        }
        const composed = composeRegisteredAddress();
        addressRegistered.value = composed;
        return composed;
    };

    if (residenceSelect && addressActual) {
        let lastAutoAddress = '';
        const dormitoryAddress = (residenceSelect.getAttribute('data-dormitory-address') || 'Общежитие').trim();

        const resolveAutoAddress = () => {
            const type = residenceSelect.value;
            if (type === 'family') {
                return syncRegisteredAddress();
            }
            if (type === 'dormitory') {
                return dormitoryAddress;
            }
            return null;
        };

        const applyAutoAddress = (force) => {
            const next = resolveAutoAddress();
            if (next === null) {
                return;
            }
            const current = addressActual.value.trim();
            if (force || current === '' || current === lastAutoAddress) {
                addressActual.value = next;
                lastAutoAddress = next;
            }
        };

        if (addressActual.value.trim() !== '') {
            const initial = addressActual.value.trim();
            const registeredVal = syncRegisteredAddress() || (addressRegistered ? addressRegistered.value.trim() : '');
            if (
                (residenceSelect.value === 'family' && initial === registeredVal)
                || (residenceSelect.value === 'dormitory' && initial === dormitoryAddress)
            ) {
                lastAutoAddress = initial;
            }
        }

        residenceSelect.addEventListener('change', () => applyAutoAddress(true));
        addressParts.forEach((input) => {
            input.addEventListener('input', () => {
                syncRegisteredAddress();
                if (residenceSelect.value === 'family') {
                    applyAutoAddress(false);
                }
            });
        });
    } else if (addressParts.length && addressRegistered) {
        addressParts.forEach((input) => {
            input.addEventListener('input', syncRegisteredAddress);
        });
    }

    const avatarForm = document.querySelector('[data-avatar-form]');
    if (avatarForm) {
        const iconsBlock = avatarForm.querySelector('[data-avatar-icons]');
        const uploadBlock = avatarForm.querySelector('[data-avatar-upload]');
        const modeInputs = avatarForm.querySelectorAll('[data-avatar-mode]');

        const syncAvatarMode = () => {
            const mode = avatarForm.querySelector('[data-avatar-mode]:checked');
            const isUpload = mode && mode.value === 'upload';
            if (iconsBlock) {
                iconsBlock.hidden = !!isUpload;
            }
            if (uploadBlock) {
                uploadBlock.hidden = !isUpload;
            }
            avatarForm.querySelectorAll('.avatar-mode-tabs__item').forEach((item) => {
                const input = item.querySelector('input');
                item.classList.toggle('is-active', !!(input && input.checked));
            });
        };

        modeInputs.forEach((input) => {
            input.addEventListener('change', syncAvatarMode);
        });
        syncAvatarMode();
    }

    document.querySelectorAll('[data-settings-block]').forEach((block) => {
        const view = block.querySelector('[data-settings-view]');
        const edit = block.querySelector('[data-settings-edit]');
        if (!view || !edit) {
            return;
        }

        const openEdit = () => {
            view.hidden = true;
            edit.hidden = false;
            const firstInput = edit.querySelector('input, textarea, select');
            if (firstInput) {
                firstInput.focus();
            }
        };
        const closeEdit = () => {
            edit.hidden = true;
            view.hidden = false;
        };

        block.querySelectorAll('[data-settings-edit-open]').forEach((button) => {
            button.addEventListener('click', openEdit);
        });
        block.querySelectorAll('[data-settings-edit-cancel]').forEach((button) => {
            button.addEventListener('click', closeEdit);
        });
    });

    const teachersSearch = document.querySelector('[data-teachers-search]');
    const teachersTable = document.querySelector('[data-teachers-table]');
    if (teachersSearch && teachersTable) {
        const rows = Array.from(teachersTable.querySelectorAll('[data-teacher-row]'));
        const emptyNode = document.querySelector('[data-teachers-empty]');

        const filterTeachers = () => {
            const query = teachersSearch.value.trim().toLowerCase();
            let visible = 0;

            rows.forEach((row) => {
                const name = row.dataset.teacherName || '';
                const match = query === '' || name.indexOf(query) !== -1;
                row.hidden = !match;
                if (match) {
                    visible += 1;
                    const numCell = row.querySelector('[data-teacher-num]');
                    if (numCell) {
                        numCell.textContent = String(visible);
                    }
                }
            });

            if (emptyNode) {
                emptyNode.hidden = visible > 0;
            }
            teachersTable.hidden = visible === 0;
        };

        teachersSearch.addEventListener('input', filterTeachers);

        const printBtn = document.querySelector('[data-teachers-print]');
        if (printBtn) {
            printBtn.addEventListener('click', () => {
                window.print();
            });
        }

        teachersTable.querySelectorAll('[data-teacher-share-max]').forEach((button) => {
            button.addEventListener('click', (event) => {
                event.preventDefault();
                event.stopPropagation();
                let text = '';
                try {
                    text = decodeURIComponent(button.dataset.shareText || '');
                } catch (e) {
                    text = button.dataset.shareText || '';
                }
                if (!text) {
                    window.alert('Нет данных для отправки.');
                    return;
                }
                // Временный шаринг в MAX: https://max.ru/:share?text=
                const shareUrl = 'https://max.ru/:share?text=' + encodeURIComponent(text);
                window.open(shareUrl, '_blank', 'noopener,noreferrer');
            });
        });

        const credentialsUrl = teachersTable.dataset.teachersCredentialsUrl;
        const csrfToken = teachersTable.dataset.csrf;
        if (credentialsUrl && csrfToken) {
            teachersTable.querySelectorAll('[data-teacher-credentials-sent]').forEach((checkbox) => {
                checkbox.addEventListener('click', (event) => {
                    event.stopPropagation();
                });

                checkbox.addEventListener('change', () => {
                    const teacherId = checkbox.dataset.teacherId;
                    if (!teacherId) {
                        return;
                    }

                    const formData = new FormData();
                    formData.append('csrf_token', csrfToken);
                    formData.append('teacher_id', teacherId);
                    formData.append('sent', checkbox.checked ? '1' : '0');

                    checkbox.disabled = true;

                    fetch(credentialsUrl, {
                        method: 'POST',
                        body: formData,
                        credentials: 'same-origin',
                    })
                        .then((response) => response.json())
                        .then((data) => {
                            if (!data.success) {
                                throw new Error(data.error || 'Не удалось сохранить отметку.');
                            }
                        })
                        .catch((error) => {
                            checkbox.checked = !checkbox.checked;
                            window.alert(error.message || 'Не удалось сохранить отметку.');
                        })
                        .finally(() => {
                            checkbox.disabled = false;
                        });
                });
            });
        }
    }

    document.querySelectorAll('[data-table-search]').forEach((input) => {
        const key = input.dataset.tableSearch;
        const table = document.querySelector(`[data-table-search-target="${key}"]`);
        if (!table) {
            return;
        }

        const rows = Array.from(table.querySelectorAll('[data-search-row]'));
        const emptyNode = document.querySelector(`[data-table-search-empty="${key}"]`);

        const filterRows = () => {
            const query = input.value.trim().toLowerCase();
            let visible = 0;

            rows.forEach((row) => {
                const text = row.dataset.searchText || '';
                const match = query === '' || text.indexOf(query) !== -1;
                row.hidden = !match;
                if (match) {
                    visible += 1;
                    const numCell = row.querySelector('[data-search-num]');
                    if (numCell) {
                        numCell.textContent = String(visible);
                    }
                }
            });

            if (emptyNode) {
                emptyNode.hidden = visible > 0;
            }
            table.hidden = visible === 0;
        };

        input.addEventListener('input', filterRows);
    });

    const syncCurriculumSem2Modes = (root, semesterValue) => {
        if (!root) {
            return;
        }
        const box = root.querySelector('[data-curriculum-sem2-modes], [data-curriculum-edit-sem2-modes]');
        const both = String(semesterValue || '') === 'both';
        if (box) {
            box.hidden = !both;
        }
        const modeLabel = root.querySelector('[data-curriculum-mode-sem1-label], [data-curriculum-edit-mode-sem1-label]');
        const attLabel = root.querySelector('[data-curriculum-att-sem1-label], [data-curriculum-edit-att-sem1-label]');
        if (modeLabel) {
            modeLabel.textContent = both
                ? '1 семестр: зачёт (Зачтено / Не зачтено)'
                : 'Зачёт (Зачтено / Не зачтено)';
        }
        if (attLabel) {
            attLabel.textContent = both
                ? '1 семестр: промежуточная аттестация'
                : 'Промежуточная аттестация';
        }
    };

    const curriculumAddForm = document.querySelector('[data-curriculum-add-form]');
    if (curriculumAddForm) {
        const addSemester = curriculumAddForm.querySelector('[name="semester"]');
        const syncAdd = () => syncCurriculumSem2Modes(curriculumAddForm, addSemester?.value || '1');
        addSemester?.addEventListener('change', syncAdd);
        syncAdd();
    }

    const curriculumEditModal = document.querySelector('[data-curriculum-edit-modal]');
    if (curriculumEditModal) {
        const idInput = curriculumEditModal.querySelector('[data-curriculum-edit-id]');
        const subjectInput = curriculumEditModal.querySelector('[data-curriculum-edit-subject]');
        const semesterSelect = curriculumEditModal.querySelector('[data-curriculum-edit-semester]');
        const teacherSelect = curriculumEditModal.querySelector('[data-curriculum-edit-teacher]');
        const teacher2Select = curriculumEditModal.querySelector('[data-curriculum-edit-teacher2]');
        const hasPartsInput = curriculumEditModal.querySelector('[data-curriculum-edit-has-parts]');
        const gradingPassInput = curriculumEditModal.querySelector('[data-curriculum-edit-grading-pass]');
        const gradingPass2Input = curriculumEditModal.querySelector('[data-curriculum-edit-grading-pass-2]');
        const attestationSelect = curriculumEditModal.querySelector('[data-curriculum-edit-attestation]');
        const attestation2Select = curriculumEditModal.querySelector('[data-curriculum-edit-attestation-2]');

        const openCurriculumEdit = (button) => {
            if (idInput) {
                idInput.value = button.dataset.itemId || '';
            }
            if (subjectInput) {
                subjectInput.value = button.dataset.subjectName || '';
            }
            if (semesterSelect) {
                semesterSelect.value = button.dataset.semester || '1';
            }
            if (teacherSelect) {
                const teacherId = button.dataset.teacherId || '';
                teacherSelect.value = teacherId === '0' ? '' : teacherId;
            }
            if (teacher2Select) {
                const teacher2Id = button.dataset.teacher2Id || '';
                teacher2Select.value = teacher2Id === '0' ? '' : teacher2Id;
            }
            if (hasPartsInput) {
                hasPartsInput.checked = button.dataset.hasParts === '1';
            }
            if (gradingPassInput) {
                gradingPassInput.checked = button.dataset.gradingMode === 'pass';
            }
            if (gradingPass2Input) {
                gradingPass2Input.checked = button.dataset.gradingMode2 === 'pass';
            }
            if (attestationSelect) {
                attestationSelect.value = button.dataset.attestationForm || '';
            }
            if (attestation2Select) {
                attestation2Select.value = button.dataset.attestationForm2 || '';
            }
            syncCurriculumSem2Modes(curriculumEditModal, semesterSelect?.value || '1');
            curriculumEditModal.hidden = false;
            document.body.classList.add('modal-open');
            if (subjectInput) {
                subjectInput.focus();
            }
        };

        semesterSelect?.addEventListener('change', () => {
            syncCurriculumSem2Modes(curriculumEditModal, semesterSelect.value);
        });

        const closeCurriculumEdit = () => {
            curriculumEditModal.hidden = true;
            document.body.classList.remove('modal-open');
        };

        document.querySelectorAll('[data-curriculum-edit-open]').forEach((button) => {
            button.addEventListener('click', () => openCurriculumEdit(button));
        });

        curriculumEditModal.querySelectorAll('[data-curriculum-edit-close]').forEach((node) => {
            node.addEventListener('click', closeCurriculumEdit);
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !curriculumEditModal.hidden) {
                closeCurriculumEdit();
            }
        });
    }

    document.querySelectorAll('[data-curriculum-part-add]').forEach((wrap) => {
        const toggle = wrap.querySelector('[data-curriculum-part-toggle]');
        const panel = wrap.querySelector('[data-curriculum-part-panel]');
        const icon = wrap.querySelector('[data-curriculum-part-toggle-icon]');
        if (!toggle || !panel) {
            return;
        }

        toggle.addEventListener('click', () => {
            const open = toggle.getAttribute('aria-expanded') === 'true';
            const nextOpen = !open;
            toggle.setAttribute('aria-expanded', nextOpen ? 'true' : 'false');
            toggle.title = nextOpen ? 'Скрыть форму' : 'Добавить раздел';
            panel.hidden = !nextOpen;
            if (icon) {
                icon.textContent = nextOpen ? '−' : '+';
            }
            if (nextOpen) {
                const input = panel.querySelector('input[name="subject_name"]');
                if (input) {
                    input.focus();
                }
            }
        });
    });

    const curriculumPartEditModal = document.querySelector('[data-curriculum-part-edit-modal]');
    if (curriculumPartEditModal) {
        const partIdInput = curriculumPartEditModal.querySelector('[data-curriculum-part-edit-id]');
        const partParentInput = curriculumPartEditModal.querySelector('[data-curriculum-part-edit-parent]');
        const partSubjectInput = curriculumPartEditModal.querySelector('[data-curriculum-part-edit-subject]');
        const partTeacherSelect = curriculumPartEditModal.querySelector('[data-curriculum-part-edit-teacher]');
        const partTeacher2Select = curriculumPartEditModal.querySelector('[data-curriculum-part-edit-teacher2]');
        const partSemesterSelect = curriculumPartEditModal.querySelector('[data-curriculum-part-edit-semester]');
        const partAttestationSelect = curriculumPartEditModal.querySelector('[data-curriculum-part-edit-attestation]');

        const openCurriculumPartEdit = (button) => {
            if (partIdInput) {
                partIdInput.value = button.dataset.itemId || '';
            }
            if (partParentInput) {
                partParentInput.value = button.dataset.parentItemId || '';
            }
            if (partSubjectInput) {
                partSubjectInput.value = button.dataset.subjectName || '';
            }
            if (partTeacherSelect) {
                const teacherId = button.dataset.teacherId || '';
                partTeacherSelect.value = teacherId === '0' ? '' : teacherId;
            }
            if (partTeacher2Select) {
                const teacher2Id = button.dataset.teacher2Id || '';
                partTeacher2Select.value = teacher2Id === '0' ? '' : teacher2Id;
            }
            if (partSemesterSelect) {
                partSemesterSelect.value = button.dataset.semester || '1';
            }
            if (partAttestationSelect) {
                partAttestationSelect.value = button.dataset.attestationForm || '';
            }
            curriculumPartEditModal.hidden = false;
            document.body.classList.add('modal-open');
            if (partSubjectInput) {
                partSubjectInput.focus();
            }
        };

        const closeCurriculumPartEdit = () => {
            curriculumPartEditModal.hidden = true;
            document.body.classList.remove('modal-open');
        };

        document.querySelectorAll('[data-curriculum-part-edit-open]').forEach((button) => {
            button.addEventListener('click', () => openCurriculumPartEdit(button));
        });

        curriculumPartEditModal.querySelectorAll('[data-curriculum-part-edit-close]').forEach((node) => {
            node.addEventListener('click', closeCurriculumPartEdit);
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !curriculumPartEditModal.hidden) {
                closeCurriculumPartEdit();
            }
        });
    }

    const curriculumModuleModal = document.querySelector('[data-curriculum-module-modal]');
    if (curriculumModuleModal) {
        const moduleIdInput = curriculumModuleModal.querySelector('[data-curriculum-module-id]');
        const moduleNumberSelect = curriculumModuleModal.querySelector('[data-curriculum-module-number]');
        const moduleTitleInput = curriculumModuleModal.querySelector('[data-curriculum-module-title]');

        const rebuildModuleNumberOptions = (currentId, currentNumber) => {
            if (!moduleNumberSelect) {
                return;
            }
            const taken = {};
            document.querySelectorAll('[data-curriculum-module-edit-open]').forEach((btn) => {
                const id = btn.getAttribute('data-module-id') || '';
                const num = btn.getAttribute('data-module-number') || '';
                if (id && num) {
                    taken[num] = id;
                }
            });
            const previous = String(currentNumber || moduleNumberSelect.value || '1');
            moduleNumberSelect.innerHTML = '';
            for (let n = 1; n <= 15; n += 1) {
                const key = String(n);
                if (taken[key] && taken[key] !== String(currentId)) {
                    continue;
                }
                const option = document.createElement('option');
                option.value = key;
                option.textContent = 'ПМ ' + (n < 10 ? '0' + n : String(n));
                if (key === previous) {
                    option.selected = true;
                }
                moduleNumberSelect.appendChild(option);
            }
            if (!moduleNumberSelect.value && moduleNumberSelect.options.length) {
                moduleNumberSelect.selectedIndex = 0;
            }
        };

        const openCurriculumModule = (button) => {
            const moduleId = button.getAttribute('data-module-id') || '';
            const moduleNumber = button.getAttribute('data-module-number') || '1';
            const moduleTitle = button.getAttribute('data-module-title') || '';
            if (moduleIdInput) {
                moduleIdInput.value = moduleId;
            }
            if (moduleTitleInput) {
                moduleTitleInput.value = moduleTitle;
            }
            rebuildModuleNumberOptions(moduleId, moduleNumber);
            curriculumModuleModal.removeAttribute('hidden');
            document.body.classList.add('modal-open');
            if (moduleTitleInput) {
                moduleTitleInput.focus();
            }
        };

        const closeCurriculumModule = () => {
            curriculumModuleModal.setAttribute('hidden', '');
            document.body.classList.remove('modal-open');
        };

        document.querySelectorAll('[data-curriculum-module-edit-open]').forEach((button) => {
            button.addEventListener('click', (event) => {
                event.preventDefault();
                event.stopPropagation();
                openCurriculumModule(button);
            });
        });

        curriculumModuleModal.querySelectorAll('[data-curriculum-module-close]').forEach((node) => {
            node.addEventListener('click', closeCurriculumModule);
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !curriculumModuleModal.hasAttribute('hidden')) {
                closeCurriculumModule();
            }
        });
    }

    const curriculumMdkModal = document.querySelector('[data-curriculum-mdk-modal]');
    if (curriculumMdkModal) {
        const mdkIdInput = curriculumMdkModal.querySelector('[data-curriculum-mdk-id]');
        const mdkModuleIdInput = curriculumMdkModal.querySelector('[data-curriculum-mdk-module-id]');
        const mdkIndexInput = curriculumMdkModal.querySelector('[data-curriculum-mdk-index]');
        const mdkCodeInput = curriculumMdkModal.querySelector('[data-curriculum-mdk-code]');
        const mdkCodeLabel = curriculumMdkModal.querySelector('[data-curriculum-mdk-code-label]');
        const mdkTitleInput = curriculumMdkModal.querySelector('[data-curriculum-mdk-title]');
        const mdkStartSelect = curriculumMdkModal.querySelector('[data-curriculum-mdk-start]');
        const mdkEndSelect = curriculumMdkModal.querySelector('[data-curriculum-mdk-end]');
        const mdkTeacherSelect = curriculumMdkModal.querySelector('[data-curriculum-mdk-teacher]');
        const mdkTeacher2Select = curriculumMdkModal.querySelector('[data-curriculum-mdk-teacher2]');
        const mdkRedirectInput = curriculumMdkModal.querySelector('[data-curriculum-mdk-redirect]');
        const mdkHasPartsInput = curriculumMdkModal.querySelector('[data-curriculum-mdk-has-parts]');
        const mdkPartsField = curriculumMdkModal.querySelector('[data-curriculum-mdk-parts-field]');
        const mdkAttestationSelect = curriculumMdkModal.querySelector('[data-curriculum-mdk-attestation]');

        const openCurriculumMdk = (button) => {
            if (mdkIdInput) {
                mdkIdInput.value = button.getAttribute('data-item-id') || '';
            }
            if (mdkModuleIdInput) {
                mdkModuleIdInput.value = button.getAttribute('data-module-id') || '';
            }
            if (mdkIndexInput) {
                mdkIndexInput.value = button.getAttribute('data-component-index') || '1';
            }
            const code = button.getAttribute('data-mdk-code') || '';
            if (mdkCodeInput) {
                mdkCodeInput.value = code;
            }
            if (mdkCodeLabel) {
                mdkCodeLabel.textContent = code || '—';
            }
            if (mdkTitleInput) {
                mdkTitleInput.value = button.getAttribute('data-component-title') || '';
            }
            if (mdkStartSelect) {
                mdkStartSelect.value = button.getAttribute('data-start-abs') || '1';
            }
            if (mdkEndSelect) {
                mdkEndSelect.value = button.getAttribute('data-end-abs') || '1';
            }
            if (mdkTeacherSelect) {
                const teacherId = button.getAttribute('data-teacher-id') || '';
                mdkTeacherSelect.value = teacherId === '0' ? '' : teacherId;
            }
            if (mdkTeacher2Select) {
                const teacher2Id = button.getAttribute('data-teacher2-id') || '';
                mdkTeacher2Select.value = teacher2Id === '0' ? '' : teacher2Id;
            }
            if (mdkRedirectInput) {
                mdkRedirectInput.value = button.getAttribute('data-redirect-tab') || 'modules';
            }
            if (mdkHasPartsInput) {
                mdkHasPartsInput.checked = button.getAttribute('data-has-parts') === '1';
            }
            if (mdkAttestationSelect) {
                mdkAttestationSelect.value = button.getAttribute('data-attestation-form') || '';
            }
            if (mdkPartsField) {
                mdkPartsField.hidden = false;
            }
            curriculumMdkModal.removeAttribute('hidden');
            document.body.classList.add('modal-open');
            if (mdkTitleInput) {
                mdkTitleInput.focus();
            }
        };

        const closeCurriculumMdk = () => {
            curriculumMdkModal.setAttribute('hidden', '');
            document.body.classList.remove('modal-open');
        };

        document.querySelectorAll('[data-curriculum-mdk-edit-open]').forEach((button) => {
            button.addEventListener('click', (event) => {
                event.preventDefault();
                event.stopPropagation();
                openCurriculumMdk(button);
            });
        });

        curriculumMdkModal.querySelectorAll('[data-curriculum-mdk-close]').forEach((node) => {
            node.addEventListener('click', closeCurriculumMdk);
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !curriculumMdkModal.hasAttribute('hidden')) {
                closeCurriculumMdk();
            }
        });
    }

    const curriculumPracticeModal = document.querySelector('[data-curriculum-practice-modal]');
    if (curriculumPracticeModal) {
        const practiceIdInput = curriculumPracticeModal.querySelector('[data-curriculum-practice-id]');
        const practiceModuleIdInput = curriculumPracticeModal.querySelector('[data-curriculum-practice-module-id]');
        const practiceCodeInput = curriculumPracticeModal.querySelector('[data-curriculum-practice-code]');
        const practiceCodeLabel = curriculumPracticeModal.querySelector('[data-curriculum-practice-code-label]');
        const practiceKindInput = curriculumPracticeModal.querySelector('[data-curriculum-practice-kind]');
        const practiceTitleInput = curriculumPracticeModal.querySelector('[data-curriculum-practice-title]');
        const practiceStartSelect = curriculumPracticeModal.querySelector('[data-curriculum-practice-start]');
        const practiceEndSelect = curriculumPracticeModal.querySelector('[data-curriculum-practice-end]');
        const practiceTeacherSelect = curriculumPracticeModal.querySelector('[data-curriculum-practice-teacher]');

        const openCurriculumPractice = (button) => {
            if (practiceIdInput) {
                practiceIdInput.value = button.getAttribute('data-item-id') || '';
            }
            if (practiceModuleIdInput) {
                practiceModuleIdInput.value = button.getAttribute('data-module-id') || '';
            }
            const code = button.getAttribute('data-practice-code') || '';
            if (practiceCodeInput) {
                practiceCodeInput.value = code;
            }
            if (practiceCodeLabel) {
                practiceCodeLabel.textContent = code || '—';
            }
            if (practiceKindInput) {
                practiceKindInput.value = button.getAttribute('data-practice-kind') || 'up';
            }
            if (practiceTitleInput) {
                practiceTitleInput.value = button.getAttribute('data-component-title') || '';
            }
            if (practiceStartSelect) {
                practiceStartSelect.value = button.getAttribute('data-start-abs') || '1';
            }
            if (practiceEndSelect) {
                practiceEndSelect.value = button.getAttribute('data-end-abs') || '1';
            }
            if (practiceTeacherSelect) {
                const teacherId = button.getAttribute('data-teacher-id') || '';
                practiceTeacherSelect.value = teacherId === '0' ? '' : teacherId;
            }
            curriculumPracticeModal.removeAttribute('hidden');
            document.body.classList.add('modal-open');
            if (practiceTitleInput) {
                practiceTitleInput.focus();
            }
        };

        const closeCurriculumPractice = () => {
            curriculumPracticeModal.setAttribute('hidden', '');
            document.body.classList.remove('modal-open');
        };

        document.querySelectorAll('[data-curriculum-practice-edit-open]').forEach((button) => {
            button.addEventListener('click', (event) => {
                event.preventDefault();
                event.stopPropagation();
                openCurriculumPractice(button);
            });
        });

        curriculumPracticeModal.querySelectorAll('[data-curriculum-practice-close]').forEach((node) => {
            node.addEventListener('click', closeCurriculumPractice);
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !curriculumPracticeModal.hasAttribute('hidden')) {
                closeCurriculumPractice();
            }
        });
    }

    const archiveEditModal = document.querySelector('[data-archive-edit-modal]');
    if (archiveEditModal) {
        const studentInput = archiveEditModal.querySelector('[data-archive-edit-student]');
        const itemInput = archiveEditModal.querySelector('[data-archive-edit-item]');
        const gradeSelect = archiveEditModal.querySelector('[data-archive-edit-grade]');
        const metaNode = archiveEditModal.querySelector('[data-archive-edit-meta]');
        const reasonCode = archiveEditModal.querySelector('[data-archive-reason-code]');
        const reasonWrap = archiveEditModal.querySelector('[data-archive-reason-text-wrap]');
        const reasonText = archiveEditModal.querySelector('[data-archive-reason-text]');

        const toggleReasonText = () => {
            const showOther = reasonCode && reasonCode.value === 'other';
            if (reasonWrap) {
                reasonWrap.hidden = !showOther;
            }
            if (reasonText) {
                reasonText.required = Boolean(showOther);
            }
        };

        const openArchiveEdit = (button) => {
            if (studentInput) {
                studentInput.value = button.dataset.studentId || '';
            }
            if (itemInput) {
                itemInput.value = button.dataset.itemId || '';
            }
            if (gradeSelect) {
                gradeSelect.value = button.dataset.currentGrade || '5';
            }
            if (metaNode) {
                metaNode.textContent = (button.dataset.studentName || '')
                    + ' · '
                    + (button.dataset.subjectName || '')
                    + (button.dataset.currentGrade ? ' · сейчас: ' + button.dataset.currentGrade : '');
            }
            if (reasonText) {
                reasonText.value = '';
            }
            toggleReasonText();
            archiveEditModal.hidden = false;
            document.body.classList.add('modal-open');
        };

        const closeArchiveEdit = () => {
            archiveEditModal.hidden = true;
            document.body.classList.remove('modal-open');
        };

        document.querySelectorAll('[data-archive-edit-open]').forEach((button) => {
            button.addEventListener('click', () => openArchiveEdit(button));
        });
        archiveEditModal.querySelectorAll('[data-archive-edit-close]').forEach((node) => {
            node.addEventListener('click', closeArchiveEdit);
        });
        if (reasonCode) {
            reasonCode.addEventListener('change', toggleReasonText);
        }
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !archiveEditModal.hidden) {
                closeArchiveEdit();
            }
        });
    }

    const archiveHistoryModal = document.querySelector('[data-archive-history-modal]');
    if (archiveHistoryModal) {
        const body = archiveHistoryModal.querySelector('[data-archive-history-body]');

        const closeArchiveHistory = () => {
            archiveHistoryModal.hidden = true;
            document.body.classList.remove('modal-open');
        };

        document.querySelectorAll('[data-archive-history-open]').forEach((button) => {
            button.addEventListener('click', (event) => {
                event.stopPropagation();
                let rows = [];
                try {
                    rows = JSON.parse(button.dataset.history || '[]');
                } catch (error) {
                    rows = [];
                }
                if (body) {
                    body.innerHTML = '';
                    rows.forEach((row) => {
                        const item = document.createElement('div');
                        item.className = 'archive-history-item';
                        const name = document.createElement('p');
                        const nameStrong = document.createElement('strong');
                        nameStrong.textContent = row.user || '—';
                        name.appendChild(nameStrong);
                        const at = document.createElement('p');
                        at.className = 'text-muted';
                        at.textContent = row.at || '';
                        const grades = document.createElement('p');
                        grades.textContent = (row.from || '—') + ' → ' + (row.to || '—');
                        const reason = document.createElement('p');
                        reason.textContent = row.reason || '';
                        item.appendChild(name);
                        item.appendChild(at);
                        item.appendChild(grades);
                        item.appendChild(reason);
                        body.appendChild(item);
                    });
                }
                archiveHistoryModal.hidden = false;
                document.body.classList.add('modal-open');
            });
        });

        archiveHistoryModal.querySelectorAll('[data-archive-history-close]').forEach((node) => {
            node.addEventListener('click', closeArchiveHistory);
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !archiveHistoryModal.hidden) {
                closeArchiveHistory();
            }
        });
    }

    const archiveDeleteModal = document.querySelector('[data-archive-delete-modal]');
    if (archiveDeleteModal) {
        const form = archiveDeleteModal.querySelector('[data-archive-delete-form]');
        const actionInput = archiveDeleteModal.querySelector('[data-archive-delete-action]');
        const yearInput = archiveDeleteModal.querySelector('[data-archive-delete-year]');
        const semesterInput = archiveDeleteModal.querySelector('[data-archive-delete-semester]');
        const metaNode = archiveDeleteModal.querySelector('[data-archive-delete-meta]');
        const ackInput = archiveDeleteModal.querySelector('[data-archive-delete-ack]');
        const textInput = archiveDeleteModal.querySelector('[data-archive-delete-text]');

        const closeArchiveDelete = () => {
            archiveDeleteModal.hidden = true;
            document.body.classList.remove('modal-open');
            if (ackInput) {
                ackInput.checked = false;
            }
            if (textInput) {
                textInput.value = '';
            }
        };

        document.querySelectorAll('[data-archive-delete-open]').forEach((button) => {
            button.addEventListener('click', () => {
                const type = button.dataset.type === 'journal' ? 'journal' : 'gradebook';
                if (actionInput) {
                    actionInput.value = type === 'journal' ? 'delete_journals' : 'delete_gradebooks';
                }
                if (yearInput) {
                    yearInput.value = button.dataset.year || '';
                }
                if (semesterInput) {
                    semesterInput.value = button.dataset.semester || '';
                }
                if (metaNode) {
                    metaNode.textContent = 'Будут удалены ' + (button.dataset.label || '');
                }
                archiveDeleteModal.hidden = false;
                document.body.classList.add('modal-open');
                if (textInput) {
                    textInput.focus();
                }
            });
        });

        archiveDeleteModal.querySelectorAll('[data-archive-delete-close]').forEach((node) => {
            node.addEventListener('click', closeArchiveDelete);
        });

        if (form) {
            form.addEventListener('submit', (event) => {
                const typed = ((textInput && textInput.value) || '').trim().toUpperCase();
                if (!ackInput || !ackInput.checked || typed !== 'УДАЛИТЬ') {
                    event.preventDefault();
                    window.alert('Отметьте согласие и введите слово УДАЛИТЬ.');
                    return;
                }
                if (textInput) {
                    textInput.value = 'УДАЛИТЬ';
                }
            });
        }

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !archiveDeleteModal.hidden) {
                closeArchiveDelete();
            }
        });
    }

    const glazPage = document.querySelector('.glaz-page');
    if (glazPage) {
        const printBtn = glazPage.querySelector('[data-glaz-print]');
        const commissionChipTemplate = document.getElementById('glaz-commission-chip-template');

        const formatGlazDate = (value) => {
            if (!value) {
                return '';
            }
            const parts = String(value).split('-');
            if (parts.length !== 3) {
                return value;
            }
            return `${parts[2]}.${parts[1]}.${parts[0]}`;
        };

        const markGlazFormDirty = (form) => {
            const statusNode = form?.querySelector('[data-glaz-status]');
            if (statusNode) {
                statusNode.textContent = 'Не сохранено — нажмите «Сохранить»';
                statusNode.dataset.state = '';
            }
        };

        const syncGlazFormDisplay = (form) => {
            const displayNode = glazPage.querySelector(
                `[data-glaz-display="${form.dataset.debtKey}"]`
            );
            if (!displayNode) {
                return;
            }

            const dateValue = form.querySelector('[name="liquidation_date"]')?.value || '';
            const timeValue = form.querySelector('[name="liquidation_time"]')?.value || '';
            const names = Array.from(form.querySelectorAll('.glaz-commission__chip-name'))
                .map((node) => node.textContent.trim())
                .filter(Boolean);

            const lineParts = [];
            const formattedDate = formatGlazDate(dateValue);
            if (formattedDate) {
                lineParts.push(formattedDate);
            }
            if (timeValue) {
                lineParts.push(timeValue);
            }

            const lines = [];
            if (lineParts.length) {
                lines.push(lineParts.join(' '));
            }
            if (names.length) {
                lines.push(names.join(', '));
            }

            displayNode.innerHTML = lines.length
                ? lines.map((line) => line.replace(/</g, '&lt;')).join('<br>')
                : '<span class="text-muted">—</span>';
        };

        const updateCommissionControls = (commissionBlock) => {
            const list = commissionBlock.querySelector('[data-glaz-commission-list]');
            const pickerWrap = commissionBlock.querySelector('.glaz-commission__picker');
            const picker = commissionBlock.querySelector('[data-glaz-commission-picker]');
            const max = parseInt(commissionBlock.dataset.max || '3', 10);
            const chips = list ? list.querySelectorAll('.glaz-commission__chip') : [];
            const selected = new Set(
                Array.from(chips).map((chip) => chip.dataset.teacherId || '')
            );

            if (picker) {
                Array.from(picker.options).forEach((option) => {
                    if (!option.value) {
                        option.hidden = false;
                        option.disabled = false;
                        return;
                    }
                    const taken = selected.has(option.value);
                    option.hidden = taken;
                    option.disabled = taken;
                });
                picker.selectedIndex = 0;
            }

            if (pickerWrap) {
                pickerWrap.hidden = chips.length >= max;
            }
        };

        const createCommissionChip = (teacherId, teacherName) => {
            if (!commissionChipTemplate) {
                return null;
            }
            const chip = commissionChipTemplate.content.firstElementChild.cloneNode(true);
            chip.dataset.teacherId = String(teacherId);
            const input = chip.querySelector('input[name="commission[]"]');
            const nameNode = chip.querySelector('.glaz-commission__chip-name');
            const removeBtn = chip.querySelector('[data-glaz-commission-remove]');
            if (input) {
                input.value = String(teacherId);
            }
            if (nameNode) {
                nameNode.textContent = teacherName;
            }
            if (removeBtn) {
                removeBtn.setAttribute('aria-label', `Убрать ${teacherName} из комиссии`);
            }
            return chip;
        };

        glazPage.querySelectorAll('[data-glaz-commission]').forEach(updateCommissionControls);

        glazPage.addEventListener('change', (event) => {
            const picker = event.target.closest('[data-glaz-commission-picker]');
            if (!picker) {
                return;
            }

            const form = picker.closest('[data-glaz-form]');
            const commissionBlock = picker.closest('[data-glaz-commission]');
            const list = commissionBlock?.querySelector('[data-glaz-commission-list]');
            const max = parseInt(commissionBlock?.dataset.max || '3', 10);
            const option = picker.options[picker.selectedIndex];
            const teacherId = option?.value || '';
            const teacherName = option?.textContent.trim() || '';

            if (!list || !teacherId || !teacherName || list.children.length >= max) {
                picker.selectedIndex = 0;
                return;
            }

            if (list.querySelector(`.glaz-commission__chip[data-teacher-id="${teacherId}"]`)) {
                picker.selectedIndex = 0;
                return;
            }

            const chip = createCommissionChip(teacherId, teacherName);
            if (!chip) {
                return;
            }
            list.appendChild(chip);
            updateCommissionControls(commissionBlock);
            if (form) {
                syncGlazFormDisplay(form);
                markGlazFormDirty(form);
            }
        });

        glazPage.addEventListener('click', (event) => {
            const removeBtn = event.target.closest('[data-glaz-commission-remove]');
            if (!removeBtn) {
                return;
            }

            const form = removeBtn.closest('[data-glaz-form]');
            const commissionBlock = removeBtn.closest('[data-glaz-commission]');
            const chip = removeBtn.closest('.glaz-commission__chip');
            if (!chip) {
                return;
            }

            chip.remove();
            if (commissionBlock) {
                updateCommissionControls(commissionBlock);
            }
            if (form) {
                syncGlazFormDisplay(form);
                markGlazFormDirty(form);
            }
        });

        if (printBtn) {
            printBtn.addEventListener('click', () => window.print());
        }

        glazPage.querySelectorAll('[data-glaz-form]').forEach((form) => {
            const statusNode = form.querySelector('[data-glaz-status]');
            const displayNode = glazPage.querySelector(
                `[data-glaz-display="${form.dataset.debtKey}"]`
            );

            const setStatus = (message, state = '') => {
                if (!statusNode) {
                    return;
                }
                statusNode.textContent = message;
                statusNode.dataset.state = state;
            };

            form.addEventListener('change', (event) => {
                if (
                    event.target.matches('[name="liquidation_date"]')
                    || event.target.matches('[name="liquidation_time"]')
                ) {
                    syncGlazFormDisplay(form);
                    setStatus('Не сохранено — нажмите «Сохранить»', '');
                }
            });

            form.addEventListener('submit', async (event) => {
                event.preventDefault();
                setStatus('Сохранение...', '');

                try {
                    const response = await fetch(form.dataset.saveUrl, {
                        method: 'POST',
                        body: new FormData(form),
                        headers: {
                            Accept: 'application/json',
                        },
                    });
                    const data = await response.json();

                    if (!data.success) {
                        setStatus(data.error || 'Ошибка сохранения.', 'error');
                        return;
                    }

                    if (displayNode) {
                        const text = data.schedule?.display_text || '';
                        displayNode.innerHTML = text !== ''
                            ? text.replace(/\n/g, '<br>')
                            : '<span class="text-muted">—</span>';
                    }

                    setStatus('Сохранено', 'success');
                } catch (error) {
                    setStatus('Ошибка сети.', 'error');
                }
            });
        });
    }

    document.querySelectorAll('[data-summary-groups-table]').forEach((table) => {
        const body = table.tBodies[0];
        if (!body) {
            return;
        }

        const buttons = table.querySelectorAll('[data-summary-sort]');
        let activeKey = table.dataset.sortKey || '';
        let activeDir = table.dataset.sortDir === 'asc' ? 'asc' : 'desc';
        if (!activeKey) {
            const preset = table.querySelector('[data-summary-sort].is-active');
            if (preset?.dataset.summarySort) {
                activeKey = preset.dataset.summarySort;
                activeDir = preset.dataset.dir === 'asc' ? 'asc' : 'desc';
                table.dataset.sortKey = activeKey;
                table.dataset.sortDir = activeDir;
            }
        }

        const renumber = () => {
            Array.from(body.rows).forEach((row, index) => {
                const cell = row.querySelector('[data-summary-row-num]');
                if (cell) {
                    cell.textContent = String(index + 1);
                }
            });
        };

        const applySort = (key, dir) => {
            const rows = Array.from(body.rows);
            rows.sort((a, b) => {
                if (key === 'group') {
                    const cmp = String(a.dataset.group || '').localeCompare(
                        String(b.dataset.group || ''),
                        'ru',
                        { numeric: true, sensitivity: 'base' }
                    );
                    return dir === 'asc' ? cmp : -cmp;
                }
                const av = parseFloat(a.dataset[key] || '0') || 0;
                const bv = parseFloat(b.dataset[key] || '0') || 0;
                return dir === 'asc' ? av - bv : bv - av;
            });
            rows.forEach((row) => body.appendChild(row));
            renumber();
            table.dataset.sortKey = key;
            table.dataset.sortDir = dir;

            buttons.forEach((btn) => {
                const isActive = btn.dataset.summarySort === key;
                btn.classList.toggle('is-active', isActive);
                btn.setAttribute('aria-pressed', isActive ? 'true' : 'false');
                if (isActive) {
                    btn.dataset.dir = dir;
                } else {
                    delete btn.dataset.dir;
                }
            });
        };

        buttons.forEach((btn) => {
            btn.addEventListener('click', () => {
                const key = btn.dataset.summarySort;
                if (!key) {
                    return;
                }
                if (activeKey === key) {
                    activeDir = activeDir === 'desc' ? 'asc' : 'desc';
                } else {
                    activeKey = key;
                    activeDir = key === 'group' ? 'asc' : 'desc';
                }
                applySort(key, activeDir);
            });
        });
    });

    const submitExportForm = (url, fields) => {
        const form = document.createElement('form');
        form.method = 'POST';
        form.action = url;
        form.style.display = 'none';
        Object.entries(fields).forEach(([name, value]) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = value;
            form.appendChild(input);
        });
        document.body.appendChild(form);
        form.submit();
    };

    const tableGroupOrder = (table) => Array.from(table?.tBodies[0]?.rows || [])
        .map((row) => row.dataset.groupId || '')
        .filter(Boolean)
        .join(',');

    document.querySelectorAll('[data-summary-export]').forEach((box) => {
        box.addEventListener('click', (event) => {
            const btn = event.target.closest('[data-export-format]');
            if (!btn) {
                return;
            }
            const format = btn.dataset.exportFormat;
            const table = document.querySelector('[data-summary-groups-table]');
            if (!format || !table || !box.dataset.exportUrl) {
                return;
            }

            submitExportForm(box.dataset.exportUrl, {
                csrf_token: box.dataset.csrf || '',
                format,
                year: box.dataset.year || '',
                sem: box.dataset.sem || '',
                source: box.dataset.source || 'journal',
                order: tableGroupOrder(table),
                sort: table.dataset.sortKey || '',
                dir: table.dataset.sortDir || 'desc',
            });
        });
    });

    document.querySelectorAll('[data-perf-export]').forEach((box) => {
        box.addEventListener('click', (event) => {
            const btn = event.target.closest('[data-export-format]');
            if (!btn || !box.dataset.exportUrl) {
                return;
            }
            const format = btn.dataset.exportFormat;
            if (!format) {
                return;
            }

            const qualityTable = document.querySelector('[data-perf-table="quality"]');
            const absoluteTable = document.querySelector('[data-perf-table="absolute"]');

            submitExportForm(box.dataset.exportUrl, {
                csrf_token: box.dataset.csrf || '',
                format,
                year: box.dataset.year || '',
                sem: box.dataset.sem || '',
                source: box.dataset.source || 'journal',
                quality_order: tableGroupOrder(qualityTable),
                absolute_order: tableGroupOrder(absoluteTable),
                quality_sort: qualityTable?.dataset.sortKey || 'quality',
                quality_dir: qualityTable?.dataset.sortDir || 'desc',
                absolute_sort: absoluteTable?.dataset.sortKey || '',
                absolute_dir: absoluteTable?.dataset.sortDir || 'desc',
            });
        });
    });

    document.querySelectorAll('[data-subject-perf-export]').forEach((box) => {
        box.addEventListener('click', (event) => {
            const btn = event.target.closest('[data-export-format]');
            if (!btn || !box.dataset.exportUrl) {
                return;
            }
            const format = btn.dataset.exportFormat;
            const table = document.querySelector('[data-subject-perf-table]');
            if (!format || !table) {
                return;
            }

            const order = Array.from(table.tBodies[0]?.rows || [])
                .map((row) => row.dataset.subjectKey || '')
                .filter(Boolean)
                .join('|');

            submitExportForm(box.dataset.exportUrl, {
                csrf_token: box.dataset.csrf || '',
                format,
                year: box.dataset.year || '',
                sem: box.dataset.sem || '',
                source: box.dataset.source || 'journal',
                specialty: box.dataset.specialty || '',
                order,
                sort: table.dataset.sortKey || '',
                dir: table.dataset.sortDir || 'desc',
            });
        });
    });

    document.querySelectorAll('[data-teacher-digital-export]').forEach((box) => {
        box.addEventListener('click', (event) => {
            const btn = event.target.closest('[data-export-format]');
            if (!btn || !box.dataset.exportUrl) {
                return;
            }
            const format = btn.dataset.exportFormat;
            const table = document.querySelector('[data-teacher-digital-table]');
            if (!format || !table) {
                return;
            }

            const order = Array.from(table.tBodies[0]?.rows || [])
                .map((row) => row.dataset.rowKey || '')
                .filter(Boolean)
                .join('|');

            submitExportForm(box.dataset.exportUrl, {
                csrf_token: box.dataset.csrf || '',
                format,
                year: box.dataset.year || '',
                sem: box.dataset.sem || '',
                source: box.dataset.source || 'manual_brs',
                order,
            });
        });
    });

    document.querySelectorAll('[data-ktp-print]').forEach((button) => {
        button.addEventListener('click', () => {
            window.print();
        });
    });

    const header = document.querySelector('.header');
    const menuBtn = header?.querySelector('.header__menu-btn');
    const menuCloseBtn = header?.querySelector('.header__nav-close');
    const headerNav = header?.querySelector('.header__nav');
    const headerOverlay = header?.querySelector('.header__overlay');

    if (header && menuBtn && headerNav) {
        const closeHeaderMenu = () => {
            header.classList.remove('header--menu-open');
            menuBtn.setAttribute('aria-expanded', 'false');
            document.body.classList.remove('body--nav-open');
        };

        const openHeaderMenu = () => {
            header.classList.add('header--menu-open');
            menuBtn.setAttribute('aria-expanded', 'true');
            document.body.classList.add('body--nav-open');
        };

        menuBtn.addEventListener('click', () => {
            if (!header.classList.contains('header--menu-open')) {
                openHeaderMenu();
            }
        });

        menuCloseBtn?.addEventListener('click', closeHeaderMenu);
        headerOverlay?.addEventListener('click', closeHeaderMenu);
        headerNav.querySelectorAll('a').forEach((link) => {
            link.addEventListener('click', closeHeaderMenu);
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                closeHeaderMenu();
            }
        });

        window.addEventListener('resize', () => {
            if (window.innerWidth > 900) {
                closeHeaderMenu();
            }
        });
    }

    document.querySelectorAll('[data-header-panel-switch]').forEach((details) => {
        document.addEventListener('click', (event) => {
            if (!(event.target instanceof Node) || details.contains(event.target)) {
                return;
            }
            details.open = false;
        });
        details.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                details.open = false;
            }
        });
    });

    const curatorGroupSearch = document.querySelector('[data-curator-group-search]');
    if (curatorGroupSearch) {
        const emptyHint = document.querySelector('[data-curator-group-empty]');
        const rows = Array.from(document.querySelectorAll('[data-curator-group-table] tbody tr'));
        const cards = Array.from(document.querySelectorAll('[data-curator-group-cards] [data-student-name]'));
        curatorGroupSearch.addEventListener('input', () => {
            const query = curatorGroupSearch.value.trim().toLowerCase();
            let visible = 0;
            rows.forEach((row) => {
                const name = row.getAttribute('data-student-name') || '';
                const match = query === '' || name.includes(query);
                row.hidden = !match;
                if (match) {
                    visible += 1;
                }
            });
            let cardVisible = 0;
            cards.forEach((card) => {
                const name = card.getAttribute('data-student-name') || '';
                const match = query === '' || name.includes(query);
                card.hidden = !match;
                if (match) {
                    cardVisible += 1;
                }
            });
            if (emptyHint) {
                emptyHint.hidden = (rows.length > 0 ? visible : cardVisible) > 0;
            }
        });
    }

    const appShell = document.getElementById('curatorShell');
    if (appShell && (document.body.classList.contains('body--curator-shell') || document.body.classList.contains('body--app-shell'))) {
        const storageKey = 'kpk_app_sidebar_collapsed';
        const backdrop = document.querySelector('[data-app-sidebar-backdrop], [data-curator-sidebar-backdrop]');
        const openBtn = document.querySelector('[data-app-sidebar-open], [data-curator-sidebar-open]');
        const toggleBtn = document.querySelector('[data-app-sidebar-toggle], [data-curator-sidebar-toggle]');
        const isMobile = () => window.matchMedia('(max-width: 960px)').matches;

        const setCollapsed = (collapsed) => {
            document.body.classList.toggle('body--curator-sidebar-collapsed', collapsed);
            document.documentElement.classList.toggle('app-sidebar-collapsed', collapsed);
            try {
                localStorage.setItem(storageKey, collapsed ? '1' : '0');
            } catch (e) {
                // ignore
            }
            if (toggleBtn) {
                toggleBtn.setAttribute('aria-label', collapsed ? 'Развернуть меню' : 'Свернуть меню');
                toggleBtn.setAttribute('title', collapsed ? 'Развернуть меню' : 'Свернуть меню');
            }
        };

        const closeMobileSidebar = () => {
            document.body.classList.remove('body--curator-sidebar-open');
            if (backdrop) {
                backdrop.hidden = true;
            }
        };

        const openMobileSidebar = () => {
            document.body.classList.add('body--curator-sidebar-open');
            if (backdrop) {
                backdrop.hidden = false;
            }
        };

        try {
            const legacy = localStorage.getItem('kpk_curator_sidebar_collapsed');
            const current = localStorage.getItem(storageKey);
            if (current === '1' || (current === null && legacy === '1')) {
                setCollapsed(true);
            }
        } catch (e) {
            // ignore
        }

        toggleBtn?.addEventListener('click', () => {
            if (isMobile()) {
                return;
            }
            setCollapsed(!document.body.classList.contains('body--curator-sidebar-collapsed'));
        });

        openBtn?.addEventListener('click', () => {
            if (document.body.classList.contains('body--curator-sidebar-open')) {
                closeMobileSidebar();
            } else {
                openMobileSidebar();
            }
        });

        backdrop?.addEventListener('click', closeMobileSidebar);

        appShell.querySelectorAll('.curator-sidebar__link').forEach((link) => {
            link.addEventListener('click', () => {
                if (isMobile()) {
                    closeMobileSidebar();
                }
            });
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                closeMobileSidebar();
            }
        });

        window.addEventListener('resize', () => {
            if (!isMobile()) {
                closeMobileSidebar();
            }
        });

        appShell.querySelector('.curator-sidebar__logout')?.addEventListener('click', () => {
            if (isMobile()) {
                closeMobileSidebar();
            }
        });

        const bottomNav = document.querySelector('.app-bottom-nav');
        if (bottomNav && location.hash === '#students') {
            bottomNav.querySelectorAll('.app-bottom-nav__item').forEach((item) => {
                const isStudents = (item.getAttribute('href') || '').includes('#students');
                item.classList.toggle('is-active', isStudents);
            });
        }
    }

    const adminInfoPage = document.querySelector('[data-admin-info]');
    if (adminInfoPage) {
        const allowedInfoSections = ['organization', 'period', 'grading', 'specialties', 'groups', 'attestation-forms', 'attendance-reasons'];
        const applyInfoSection = () => {
            const hash = (location.hash || '').replace('#', '');
            const fallback = adminInfoPage.getAttribute('data-default-section') || 'organization';
            const section = allowedInfoSections.indexOf(hash) !== -1 ? hash : fallback;
            document.documentElement.setAttribute('data-info-section', section);
            document.querySelectorAll('[data-info-nav]').forEach((link) => {
                link.classList.toggle('is-active', link.getAttribute('data-info-nav') === section);
            });
            window.scrollTo(0, 0);
        };
        applyInfoSection();
        window.addEventListener('hashchange', applyInfoSection);
    }

    const groupSheet = document.querySelector('[data-group-sheet]');
    if (groupSheet) {
        const openBtns = document.querySelectorAll('[data-group-sheet-open]');
        const closeBtns = groupSheet.querySelectorAll('[data-group-sheet-close]');
        const searchInput = groupSheet.querySelector('[data-group-sheet-search]');
        const options = Array.from(groupSheet.querySelectorAll('[data-group-label]'));

        const openSheet = () => {
            groupSheet.hidden = false;
            document.body.classList.add('body--app-sheet-open');
            const list = groupSheet.querySelector('[data-group-sheet-list]');
            if (list) {
                list.scrollTop = 0;
            }
            if (searchInput && window.matchMedia('(min-width: 961px)').matches) {
                searchInput.focus();
            }
        };

        const closeSheet = () => {
            groupSheet.hidden = true;
            document.body.classList.remove('body--app-sheet-open');
        };

        openBtns.forEach((btn) => btn.addEventListener('click', openSheet));
        closeBtns.forEach((btn) => btn.addEventListener('click', closeSheet));

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !groupSheet.hidden) {
                closeSheet();
            }
        });

        searchInput?.addEventListener('input', () => {
            const q = searchInput.value.trim().toLowerCase();
            options.forEach((opt) => {
                const label = opt.getAttribute('data-group-label') || '';
                opt.hidden = q !== '' && !label.includes(q);
            });
        });
    }

    document.querySelectorAll('[data-igo-root]').forEach((root) => {
        const url = root.getAttribute('data-igo-url') || '';
        const transferUrl = root.getAttribute('data-transfer-url') || '';
        const csrfToken = root.getAttribute('data-csrf') || '';
        if (!url && !transferUrl) {
            return;
        }

        const saveFlag = async (btn, endpoint, failMsg, netMsg) => {
            const studentId = btn.getAttribute('data-student-id') || '';
            const year = btn.getAttribute('data-year') || '';
            const semester = btn.getAttribute('data-semester') || '';
            const enabledNow = btn.getAttribute('data-enabled') === '1';
            const nextEnabled = enabledNow ? '0' : '1';

            btn.disabled = true;
            const formData = new FormData();
            formData.append('csrf_token', csrfToken);
            formData.append('student_id', studentId);
            formData.append('academic_year', year);
            formData.append('semester', semester);
            formData.append('enabled', nextEnabled);

            try {
                const response = await fetch(endpoint, {
                    method: 'POST',
                    body: formData,
                    credentials: 'same-origin',
                });
                const data = await response.json();
                if (!data || !data.success) {
                    window.alert((data && data.error) || failMsg);
                    btn.disabled = false;
                    return;
                }
                window.location.reload();
            } catch (err) {
                window.alert(netMsg);
                btn.disabled = false;
            }
        };

        root.addEventListener('click', async (event) => {
            const igoBtn = event.target.closest('[data-igo-toggle]');
            if (igoBtn && root.contains(igoBtn) && !igoBtn.disabled && url) {
                const enabledNow = igoBtn.getAttribute('data-enabled') === '1';
                const confirmMsg = enabledNow
                    ? 'Снять отметку ИГО у студента?'
                    : 'Отметить студента как ИГО на этот семестр? Пустые оценки не будут требоваться.';
                if (!window.confirm(confirmMsg)) {
                    return;
                }
                await saveFlag(igoBtn, url, 'Не удалось сохранить ИГО.', 'Ошибка сети при сохранении ИГО.');
                return;
            }

            const transferBtn = event.target.closest('[data-transfer-toggle]');
            if (!transferBtn || !root.contains(transferBtn) || transferBtn.disabled || !transferUrl) {
                return;
            }
            const enabledNow = transferBtn.getAttribute('data-enabled') === '1';
            const confirmMsg = enabledNow
                ? 'Снять отметку переноса сессии у студента?'
                : 'Отметить перенос сессии у студента? Он не будет учитываться в успеваемости группы.';
            if (!window.confirm(confirmMsg)) {
                return;
            }
            await saveFlag(
                transferBtn,
                transferUrl,
                'Не удалось сохранить перенос сессии.',
                'Ошибка сети при сохранении переноса сессии.'
            );
        });
    });
});
