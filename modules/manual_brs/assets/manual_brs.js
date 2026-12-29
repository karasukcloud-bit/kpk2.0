(function () {
    const config = window.MANUAL_BRS_CONFIG || { lessonsTotal: 0, brs: {} };
    const brs = config.brs || {};

    function brsNum(key, fallback) {
        const value = brs[key];
        if (value === undefined || value === null || value === '') {
            return fallback;
        }
        const num = Number(value);
        return Number.isNaN(num) ? fallback : num;
    }

    function formatNum(value, decimals) {
        if (value === null || value === undefined || Number.isNaN(value)) {
            return '—';
        }
        const fixed = Number(value).toFixed(decimals);
        return fixed.replace(/\.?0+$/, '');
    }

    function syncPaInputInRow(row, paPoints) {
        const input = row.querySelector('[data-manual-brs-pa]');
        const value = paPoints == null || paPoints === '' ? '' : String(paPoints);
        if (input) {
            input.value = value;
        }
        row.setAttribute('data-pa-points', value);
    }

    function renderSemesterHtml(grade, points) {
        if (grade === null || grade === undefined || grade === '') {
            return '<span class="text-muted">—</span>';
        }
        const gradeNum = Math.max(2, Math.min(5, parseInt(grade, 10) || 2));
        let html = '<div class="journal-total">'
            + '<span class="journal-total__grade journal-total__grade--' + gradeNum + '">'
            + gradeNum
            + '</span>';
        if (points !== null && points !== undefined && points !== '') {
            html += '<span class="journal-total__points">' + formatNum(Number(points), 1) + '</span>';
        }
        return html + '</div>';
    }

    function syncStage1QuickSelectInRow(row, quickGrade) {
        const select = row.querySelector('[data-manual-brs-stage1-quick]');
        const value = quickGrade == null || quickGrade === '' ? '' : String(quickGrade);
        if (select) {
            select.value = value;
        }
        row.setAttribute('data-stage1-quick-grade', value);
    }

    function setStageCell(cell, filled, display) {
        if (!cell) {
            return;
        }
        const isFilled = !!filled && display;
        cell.textContent = isFilled ? display : '—';
        cell.classList.toggle('manual-brs-stage-cell--filled', isFilled);
        cell.classList.toggle('manual-brs-stage-cell--empty', !isFilled);
    }

    function syncStageBadges(row) {
        const s1Filled = row && row.getAttribute('data-stage1-filled') === '1';
        const s2Filled = row && row.getAttribute('data-stage2-filled') === '1';
        [1, 2].forEach((stage) => {
            const filled = stage === 1 ? s1Filled : s2Filled;
            const badge = document.querySelector('[data-manual-brs-stage-badge="' + stage + '"]');
            const block = document.querySelector('[data-manual-brs-stage-block="' + stage + '"]');
            if (badge) {
                badge.textContent = filled ? 'заполнено' : 'не заполнено';
                badge.classList.toggle('manual-brs-stage__badge--filled', filled);
                badge.classList.toggle('manual-brs-stage__badge--empty', !filled);
            }
            if (block) {
                block.classList.toggle('is-filled', filled);
                block.classList.toggle('is-empty', !filled);
            }
        });
    }

    function updateRowSemester(row, data) {
        const periodCell = row.querySelector('[data-manual-brs-period-cell]');
        const stage1Cell = row.querySelector('[data-manual-brs-stage1-cell]');
        const stage2Cell = row.querySelector('[data-manual-brs-stage2-cell]');
        const semesterCell = row.querySelector('[data-manual-brs-semester-cell]');
        if (periodCell) {
            const display = data.period_display
                || (data.calc && data.calc.display)
                || '';
            if (display !== undefined) {
                periodCell.textContent = display || '—';
            }
        }
        if (data.stage1_filled !== undefined || data.stage1_display !== undefined) {
            const filled = data.stage1_filled !== undefined
                ? !!data.stage1_filled
                : !!data.stage1_display;
            const display = data.stage1_display || '';
            setStageCell(stage1Cell, filled, display);
            row.setAttribute('data-stage1-filled', filled && display ? '1' : '0');
        }
        if (data.stage2_filled !== undefined || data.stage2_display !== undefined) {
            const filled = data.stage2_filled !== undefined
                ? !!data.stage2_filled
                : !!data.stage2_display;
            const display = data.stage2_display || '';
            setStageCell(stage2Cell, filled, display);
            row.setAttribute('data-stage2-filled', filled && display ? '1' : '0');
        }
        if (data.points !== undefined) {
            row.setAttribute('data-points', data.points != null ? String(data.points) : '');
        }
        if (data.grade !== undefined) {
            row.setAttribute('data-grade', data.grade != null ? String(data.grade) : '');
        }
        if (data.semester_grade !== undefined) {
            row.setAttribute(
                'data-semester-grade',
                data.semester_grade != null && data.semester_grade !== '' ? String(data.semester_grade) : ''
            );
        }
        if (semesterCell) {
            if (data.semester_html) {
                semesterCell.innerHTML = data.semester_html;
            } else {
                semesterCell.innerHTML = renderSemesterHtml(data.semester_grade, data.semester_points);
            }
        }
        if (data.pa_points !== undefined) {
            syncPaInputInRow(row, data.pa_points);
        }
        if (data.stage1_quick_grade !== undefined) {
            syncStage1QuickSelectInRow(row, data.stage1_quick_grade);
        }
        if (activeRow === row) {
            syncStageBadges(row);
        }
    }

    function applyRowsPayload(rowsMap) {
        if (!rowsMap || typeof rowsMap !== 'object') {
            return;
        }
        document.querySelectorAll('[data-manual-brs-open]').forEach((row) => {
            const sid = row.getAttribute('data-student-id');
            if (!sid || !rowsMap[sid]) {
                return;
            }
            updateRowSemester(row, rowsMap[sid]);
        });
    }

    const lessonsForm = document.querySelector('[data-manual-brs-lessons-form]');
    const lessonsInput = document.querySelector('[data-manual-brs-lessons-input]');
    const lessonsStatus = document.querySelector('[data-manual-brs-lessons-status]');
    const lessonsLabel = document.querySelector('[data-manual-brs-lessons-label]');
    let runCalculate = function () {};
    let lessonsTimer = null;
    let lessonsSaving = false;
    let lessonsLastSaved = lessonsInput
        ? String(parseInt(lessonsInput.value, 10) || 0)
        : '';

    function setLessonsStatus(text) {
        if (lessonsStatus) {
            lessonsStatus.textContent = text || '';
        }
    }

    function attendanceMax() {
        return Math.max(0, Number(config.lessonsTotal) || 0);
    }

    function syncAttendanceFieldLimits() {
        const max = attendanceMax();
        document.querySelectorAll(
            '[data-manual-brs-field="absent"], [data-manual-brs-field="late"], [data-manual-brs-field="activity"]'
        ).forEach((input) => {
            input.setAttribute('max', String(max));
            let n = parseInt(input.value, 10);
            if (Number.isNaN(n) || n < 0) {
                n = 0;
            }
            if (n > max) {
                n = max;
            }
            if (String(n) !== String(input.value)) {
                input.value = String(n);
            }
        });
    }

    function clampAttendanceInput(input) {
        const max = attendanceMax();
        let n = parseInt(input.value, 10);
        if (Number.isNaN(n) || n < 0) {
            n = 0;
        }
        if (n > max) {
            n = max;
        }
        if (String(n) !== String(input.value)) {
            input.value = String(n);
        }
    }

    function applyLessonsTotal(value) {
        const n = Math.max(0, Math.min(200, parseInt(value, 10) || 0));
        config.lessonsTotal = n;
        if (lessonsLabel) {
            lessonsLabel.textContent = String(n);
        }
        syncAttendanceFieldLimits();
        runCalculate();
        return n;
    }

    async function saveLessonsTotal() {
        if (!lessonsForm || !lessonsInput || lessonsSaving) {
            return;
        }
        const value = String(Math.max(0, Math.min(200, parseInt(lessonsInput.value, 10) || 0)));
        if (value === lessonsLastSaved) {
            setLessonsStatus('');
            return;
        }
        lessonsInput.value = value;
        lessonsSaving = true;
        setLessonsStatus('Сохранение…');
        try {
            const response = await fetch(window.location.href, {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: new FormData(lessonsForm),
            });
            const data = await response.json();
            if (!data.success) {
                throw new Error(data.error || 'Ошибка сохранения');
            }
            lessonsLastSaved = String(data.lessons_total != null ? data.lessons_total : value);
            applyLessonsTotal(lessonsLastSaved);
            applyRowsPayload(data.rows);
            setLessonsStatus('Сохранено');
            window.setTimeout(() => {
                if (lessonsStatus && lessonsStatus.textContent === 'Сохранено') {
                    setLessonsStatus('');
                }
            }, 1500);
        } catch (err) {
            setLessonsStatus(err.message || 'Не удалось сохранить');
        } finally {
            lessonsSaving = false;
            const current = String(Math.max(0, Math.min(200, parseInt(lessonsInput.value, 10) || 0)));
            if (current !== lessonsLastSaved) {
                scheduleLessonsSave();
            }
        }
    }

    function scheduleLessonsSave() {
        if (lessonsTimer) {
            window.clearTimeout(lessonsTimer);
        }
        lessonsTimer = window.setTimeout(saveLessonsTotal, 400);
    }

    if (lessonsForm && lessonsInput) {
        lessonsForm.addEventListener('submit', (event) => {
            event.preventDefault();
            saveLessonsTotal();
        });
        lessonsInput.addEventListener('change', saveLessonsTotal);
        lessonsInput.addEventListener('input', scheduleLessonsSave);
        lessonsInput.addEventListener('blur', saveLessonsTotal);
    }

    const modal = document.querySelector('[data-manual-brs-modal]');
    if (!modal) {
        return;
    }

    const form = modal.querySelector('[data-manual-brs-form]');
    const studentIdInput = modal.querySelector('[data-manual-brs-student-id]');
    const studentLabel = modal.querySelector('[data-manual-brs-student-label]');
    const paModalSelect = modal.querySelector('[data-manual-brs-pa-modal]');
    const currentAvgNode = modal.querySelector('[data-manual-brs-current-avg]');
    const controlAvgNode = modal.querySelector('[data-manual-brs-control-avg]');
    const totalNode = modal.querySelector('[data-manual-brs-total]');
    const statusNode = modal.querySelector('[data-manual-brs-form-status]');
    const semesterMarksInput = modal.querySelector('[data-manual-brs-semester-marks]');
    const semesterMarksAvgNode = modal.querySelector('[data-manual-brs-semester-marks-avg]');

    function gradeFromSemesterMarks(raw) {
        const marks = parseMarks(raw);
        if (!marks.length) {
            return null;
        }
        if (marks.indexOf(2) !== -1) {
            return 2;
        }
        const mean = marks.reduce((a, b) => a + b, 0) / marks.length;
        return Math.max(2, Math.min(5, Math.round(mean)));
    }
    const paForm = document.querySelector('[data-manual-brs-pa-form]');
    const paStudentInput = paForm ? paForm.querySelector('[data-manual-brs-pa-student]') : null;
    const paValueInput = paForm ? paForm.querySelector('[data-manual-brs-pa-value]') : null;
    let activeRow = null;

    function stageField(stage, field) {
        return modal.querySelector(
            '[data-manual-brs-stage="' + stage + '"][data-manual-brs-field="' + field + '"]'
        );
    }

    function stageAvgNode(stage, field) {
        return modal.querySelector('[data-manual-brs-stage-avg="' + stage + '-' + field + '"]');
    }

    function parseMarks(raw) {
        return String(raw || '')
            .replace(/[^2-5]/g, '')
            .split('')
            .map((digit) => parseInt(digit, 10))
            .filter((n) => n >= 2 && n <= 5);
    }

    function filterMarksInput(input) {
        const cleaned = String(input.value || '').replace(/[^2-5]/g, '');
        if (input.value !== cleaned) {
            const pos = input.selectionStart;
            const removed = String(input.value || '').length - cleaned.length;
            input.value = cleaned;
            if (typeof pos === 'number') {
                const next = Math.max(0, pos - removed);
                input.setSelectionRange(next, next);
            }
        }
    }

    function avg(marks) {
        if (!marks.length) {
            return null;
        }
        return Math.round((marks.reduce((a, b) => a + b, 0) / marks.length) * 100) / 100;
    }

    function pointsToGrade(points) {
        if (points >= brsNum('scale_5', 75)) {
            return 5;
        }
        if (points >= brsNum('scale_4', 65)) {
            return 4;
        }
        if (points >= brsNum('scale_3', 50)) {
            return 3;
        }
        return 2;
    }

    function gradeToMidPoints(grade) {
        const scale3 = brsNum('scale_3', 50);
        const scale4 = brsNum('scale_4', 65);
        const scale5 = brsNum('scale_5', 75);
        const g = Math.max(2, Math.min(5, parseInt(grade, 10) || 2));
        if (g === 5) {
            return Math.round(((scale5 + 100) / 2) * 10) / 10;
        }
        if (g === 4) {
            return Math.round(((scale4 + scale5) / 2) * 10) / 10;
        }
        if (g === 3) {
            return Math.round(((scale3 + scale4) / 2) * 10) / 10;
        }
        return Math.round(((0 + scale3) / 2) * 10) / 10;
    }

    function stageHasData(stage) {
        return stage.currentMarks.length > 0
            || stage.controlMarks.length > 0
            || stage.absent > 0
            || stage.late > 0
            || stage.activity > 0;
    }

    function calcStagePoints(stage) {
        if (!stageHasData(stage)) {
            return null;
        }
        const lessonsTotal = attendanceMax();
        let absent = stage.absent;
        let late = stage.late;
        let activity = stage.activity;
        if (lessonsTotal > 0) {
            absent = Math.min(absent, lessonsTotal);
            late = Math.min(late, lessonsTotal);
            activity = Math.min(activity, lessonsTotal);
        } else {
            absent = 0;
            late = 0;
            activity = 0;
        }
        const attended = Math.max(0, lessonsTotal - absent);
        if (late > attended) {
            late = attended;
        }
        if (activity > attended) {
            activity = attended;
        }
        const notLate = Math.max(0, attended - late);
        const currentAvg = avg(stage.currentMarks);
        let controlAvg = avg(stage.controlMarks);
        if (controlAvg === null) {
            controlAvg = 2;
        }

        let points = 0;
        if (currentAvg !== null) {
            points += (currentAvg / 5) * brsNum('weight_current', 30);
        }
        points += (controlAvg / 5) * brsNum('weight_control', 45);
        if (lessonsTotal > 0) {
            points += (brsNum('weight_attendance', 10) / lessonsTotal) * attended;
            if (attended > 0) {
                points += (brsNum('weight_punctuality', 5) / attended) * notLate;
                points += (brsNum('weight_activity', 5) / attended) * activity;
            }
        }
        return Math.round(Math.max(0, Math.min(100, points)) * 10) / 10;
    }

    function readStage(stage) {
        const current = stageField(stage, 'current');
        const control = stageField(stage, 'control');
        const absent = stageField(stage, 'absent');
        const late = stageField(stage, 'late');
        const activity = stageField(stage, 'activity');
        const max = attendanceMax();
        const cap = (input) => {
            let n = Math.max(0, parseInt(input ? input.value : '0', 10) || 0);
            if (n > max) {
                n = max;
                if (input) {
                    input.value = String(n);
                }
            }
            return n;
        };
        return {
            currentMarks: parseMarks(current ? current.value : ''),
            controlMarks: parseMarks(control ? control.value : ''),
            currentInput: current ? String(current.value || '').trim() : '',
            controlInput: control ? String(control.value || '').trim() : '',
            absent: cap(absent),
            late: cap(late),
            activity: cap(activity),
        };
    }

    function calculate() {
        const s1 = readStage(1);
        const s2 = readStage(2);
        const currentMarks = s1.currentMarks.concat(s2.currentMarks);
        const controlMarks = s1.controlMarks.concat(s2.controlMarks);
        const currentAvg = avg(currentMarks);
        const controlAvg = avg(controlMarks);
        const s1CurrentAvg = avg(s1.currentMarks);
        const s1ControlAvg = avg(s1.controlMarks);
        const s2CurrentAvg = avg(s2.currentMarks);
        const s2ControlAvg = avg(s2.controlMarks);

        const setAvg = (node, value) => {
            if (node) {
                node.textContent = value === null ? '—' : formatNum(value, 2);
            }
        };
        setAvg(stageAvgNode(1, 'current'), s1CurrentAvg);
        setAvg(stageAvgNode(1, 'control'), s1ControlAvg);
        setAvg(stageAvgNode(2, 'current'), s2CurrentAvg);
        setAvg(stageAvgNode(2, 'control'), s2ControlAvg);
        setAvg(currentAvgNode, currentAvg);
        setAvg(controlAvgNode, controlAvg);

        const halfPoints = [];
        let usedQuick = false;
        if (stageHasData(s1)) {
            const s1Points = calcStagePoints(s1);
            if (s1Points !== null) {
                halfPoints.push(s1Points);
            }
        } else {
            const quickRaw = activeRow
                ? String(activeRow.getAttribute('data-stage1-quick-grade') || '').trim()
                : '';
            const quickGrade = parseInt(quickRaw, 10);
            if (quickGrade >= 2 && quickGrade <= 5) {
                halfPoints.push(gradeToMidPoints(quickGrade));
                usedQuick = true;
            }
        }
        if (stageHasData(s2)) {
            const s2Points = calcStagePoints(s2);
            if (s2Points !== null) {
                halfPoints.push(s2Points);
            }
        }

        const semesterMarksRaw = semesterMarksInput ? semesterMarksInput.value : '';
        const semesterMarks = parseMarks(semesterMarksRaw);
        const semesterOverride = gradeFromSemesterMarks(semesterMarksRaw);
        if (semesterMarksAvgNode) {
            semesterMarksAvgNode.textContent = semesterOverride !== null
                ? String(semesterOverride)
                : '—';
        }

        const modalTwoNotice = modal.querySelector('[data-manual-brs-modal-two-notice]');
        const modalTwoText = modal.querySelector('[data-manual-brs-modal-two-text]');
        const showModalTwo = (currentGrade) => {
            if (!modalTwoNotice) {
                return;
            }
            const prevTwo = semesterMarks.indexOf(2) !== -1;
            const currentTwo = currentGrade === 2;
            modalTwoNotice.hidden = !prevTwo && !currentTwo;
            if (!modalTwoText || modalTwoNotice.hidden) {
                return;
            }
            if (prevTwo && currentTwo) {
                modalTwoText.textContent = 'За текущий семестр и в отметках по семестрам вышла 2, поэтому итоговая оценка тоже 2.';
            } else if (prevTwo) {
                modalTwoText.textContent = 'В отметках по семестрам есть 2, поэтому итоговая оценка тоже 2.';
            } else {
                modalTwoText.textContent = 'За текущий семестр вышла 2, поэтому итоговая оценка тоже 2.';
            }
        };

        if (!halfPoints.length) {
            totalNode.textContent = semesterOverride !== null ? String(semesterOverride) : '—';
            showModalTwo(null);
            return semesterOverride !== null
                ? { points: null, grade: semesterOverride, display: String(semesterOverride) }
                : null;
        }

        const points = Math.round(
            (halfPoints.reduce((a, b) => a + b, 0) / halfPoints.length) * 10
        ) / 10;
        const periodGrade = usedQuick && halfPoints.length === 1
            ? parseInt(String(activeRow.getAttribute('data-stage1-quick-grade') || '2'), 10)
            : pointsToGrade(points);

        let paRaw = paModalSelect ? String(paModalSelect.value || '').trim().replace(',', '.') : '';
        let paPoints = null;
        if (paRaw !== '') {
            const paNum = Number(paRaw);
            if (!Number.isNaN(paNum)) {
                paPoints = Math.max(0, Math.min(100, Math.round(paNum)));
            }
        }

        let finalPoints = points;
        let finalGrade = periodGrade;
        if (paPoints !== null) {
            finalPoints = Math.round(((points + paPoints) / 2) * 10) / 10;
            finalGrade = paPoints < 60 ? 2 : pointsToGrade(finalPoints);
        }

        if (finalGrade !== 2 && semesterOverride !== null) {
            totalNode.textContent = String(semesterOverride);
        } else {
            totalNode.textContent = formatNum(finalPoints, 1) + ' → ' + finalGrade;
        }
        showModalTwo(finalGrade);
        return { points: points, grade: periodGrade, display: formatNum(points, 1) + ' → ' + periodGrade };
    }
    runCalculate = calculate;

    function openModal(row) {
        activeRow = row;
        studentIdInput.value = row.getAttribute('data-student-id') || '';
        studentLabel.textContent = row.getAttribute('data-student-name') || '';
        const map = {
            1: {
                current: 'data-s1-current',
                control: 'data-s1-control',
                absent: 'data-s1-absent',
                late: 'data-s1-late',
                activity: 'data-s1-activity',
            },
            2: {
                current: 'data-s2-current',
                control: 'data-s2-control',
                absent: 'data-s2-absent',
                late: 'data-s2-late',
                activity: 'data-s2-activity',
            },
        };
        [1, 2].forEach((stage) => {
            Object.keys(map[stage]).forEach((field) => {
                const input = stageField(stage, field);
                if (!input) {
                    return;
                }
                const raw = row.getAttribute(map[stage][field]);
                input.value = field === 'current' || field === 'control'
                    ? (raw || '')
                    : (raw || '0');
            });
        });
        if (paModalSelect) {
            paModalSelect.value = row.getAttribute('data-pa-points') || '';
        }
        if (semesterMarksInput) {
            semesterMarksInput.value = row.getAttribute('data-semester-marks') || '';
        }
        if (statusNode) {
            statusNode.textContent = '';
        }
        syncAttendanceFieldLimits();
        syncStageBadges(row);
        calculate();
        modal.removeAttribute('hidden');
        document.body.classList.add('modal-open');
        const first = stageField(1, 'current');
        if (first) {
            first.focus();
        }
    }

    function closeModal() {
        modal.setAttribute('hidden', '');
        document.body.classList.remove('modal-open');
        activeRow = null;
    }

    document.querySelectorAll('[data-manual-brs-open]').forEach((row) => {
        row.addEventListener('click', () => openModal(row));
    });

    modal.querySelectorAll('[data-manual-brs-close]').forEach((node) => {
        node.addEventListener('click', closeModal);
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !modal.hasAttribute('hidden')) {
            closeModal();
        }
    });

    modal.querySelectorAll('[data-manual-brs-field="current"], [data-manual-brs-field="control"]').forEach((input) => {
        input.addEventListener('input', () => {
            filterMarksInput(input);
            calculate();
        });
    });
    if (semesterMarksInput) {
        semesterMarksInput.addEventListener('input', () => {
            filterMarksInput(semesterMarksInput);
            calculate();
        });
    }

    modal.querySelectorAll(
        '[data-manual-brs-field="absent"], [data-manual-brs-field="late"], [data-manual-brs-field="activity"]'
    ).forEach((input) => {
        input.addEventListener('input', () => {
            clampAttendanceInput(input);
            calculate();
        });
        input.addEventListener('change', () => {
            clampAttendanceInput(input);
            calculate();
        });
    });

    syncAttendanceFieldLimits();

    if (paModalSelect) {
        paModalSelect.addEventListener('input', () => {
            calculate();
        });
        paModalSelect.addEventListener('change', () => {
            clampPaPointsInput(paModalSelect);
            calculate();
        });
    }

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (statusNode) {
            statusNode.textContent = 'Сохранение…';
        }
        try {
            const response = await fetch(window.location.href, {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: new FormData(form),
            });
            const raw = await response.text();
            let data;
            try {
                data = JSON.parse(raw);
            } catch (parseErr) {
                throw new Error('Сервер вернул не JSON. Обновите страницу и попробуйте снова.');
            }
            if (!data.success) {
                throw new Error(data.error || 'Ошибка сохранения');
            }
            const calc = data.calc || {};
            const s1 = readStage(1);
            const s2 = readStage(2);
            if (activeRow) {
                activeRow.setAttribute('data-s1-current', s1.currentInput);
                activeRow.setAttribute('data-s1-control', s1.controlInput);
                activeRow.setAttribute('data-s1-absent', String(s1.absent));
                activeRow.setAttribute('data-s1-late', String(s1.late));
                activeRow.setAttribute('data-s1-activity', String(s1.activity));
                activeRow.setAttribute('data-s2-current', s2.currentInput);
                activeRow.setAttribute('data-s2-control', s2.controlInput);
                activeRow.setAttribute('data-s2-absent', String(s2.absent));
                activeRow.setAttribute('data-s2-late', String(s2.late));
                activeRow.setAttribute('data-s2-activity', String(s2.activity));
                activeRow.setAttribute('data-points', calc.points != null ? String(calc.points) : '');
                activeRow.setAttribute('data-grade', calc.grade != null ? String(calc.grade) : '');
                activeRow.setAttribute(
                    'data-semester-marks',
                    semesterMarksInput ? String(semesterMarksInput.value || '') : ''
                );
                updateRowSemester(activeRow, data);
            }
            if (statusNode) {
                statusNode.textContent = 'Сохранено';
            }
            closeModal();
        } catch (err) {
            if (statusNode) {
                statusNode.textContent = err.message || 'Не удалось сохранить';
            }
        }
    });

    function clampPaPointsInput(input) {
        if (!input) {
            return;
        }
        let raw = String(input.value || '').trim().replace(',', '.');
        if (raw === '') {
            input.value = '';
            return;
        }
        let num = Number(raw);
        if (Number.isNaN(num)) {
            input.value = '';
            return;
        }
        num = Math.max(0, Math.min(100, Math.round(num)));
        input.value = String(num);
    }

    async function savePaFromInput(input) {
        if (!paForm || !paStudentInput || !paValueInput || !input) {
            return;
        }
        clampPaPointsInput(input);
        const row = input.closest('tr');
        const studentId = input.getAttribute('data-student-id') || '';
        const prev = row ? (row.getAttribute('data-pa-points') || '') : '';
        const next = String(input.value || '');
        if (prev === next) {
            return;
        }
        paStudentInput.value = studentId;
        paValueInput.value = next;
        input.disabled = true;
        try {
            const response = await fetch(window.location.href, {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: new FormData(paForm),
            });
            const data = await response.json();
            if (!data.success) {
                throw new Error(data.error || 'Ошибка сохранения ПА');
            }
            if (row) {
                updateRowSemester(row, data);
            }
        } catch (err) {
            alert(err.message || 'Не удалось сохранить ПА');
            if (row) {
                input.value = prev;
            }
        } finally {
            input.disabled = false;
        }
    }

    document.querySelectorAll('[data-manual-brs-pa]').forEach((input) => {
        input.addEventListener('change', () => {
            savePaFromInput(input);
        });
        input.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') {
                event.preventDefault();
                input.blur();
            }
        });
    });

    // TEMPORARY: быстрая оценка КН без формы
    const quickForm = document.querySelector('[data-manual-brs-stage1-quick-form]');
    const quickStudentInput = quickForm
        ? quickForm.querySelector('[data-manual-brs-stage1-quick-student]')
        : null;
    const quickValueInput = quickForm
        ? quickForm.querySelector('[data-manual-brs-stage1-quick-value]')
        : null;

    document.querySelectorAll('[data-manual-brs-stage1-quick]').forEach((select) => {
        select.addEventListener('change', async () => {
            if (!quickForm || !quickStudentInput || !quickValueInput) {
                return;
            }
            const row = select.closest('tr');
            quickStudentInput.value = select.getAttribute('data-student-id') || '';
            quickValueInput.value = select.value;
            select.disabled = true;
            try {
                const response = await fetch(window.location.href, {
                    method: 'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    body: new FormData(quickForm),
                });
                const data = await response.json();
                if (!data.success) {
                    throw new Error(data.error || 'Ошибка сохранения оценки КН');
                }
                if (row) {
                    updateRowSemester(row, data);
                }
            } catch (err) {
                alert(err.message || 'Не удалось сохранить оценку КН');
            } finally {
                select.disabled = false;
            }
        });
    });

    const fillPrintValues = () => {
        document.querySelectorAll('.manual-brs-print-value').forEach((el) => el.remove());
        document.querySelectorAll('.manual-brs-pa-select, .manual-brs-pa-input').forEach((field) => {
            const span = document.createElement('span');
            span.className = 'manual-brs-print-value';
            const raw = field.tagName === 'SELECT'
                ? (field.value || '')
                : String(field.value || '').trim();
            span.textContent = raw !== '' ? raw : '—';
            field.insertAdjacentElement('afterend', span);
        });
    };

    document.querySelectorAll('[data-manual-brs-print]').forEach((button) => {
        button.addEventListener('click', () => window.print());
    });
    window.addEventListener('beforeprint', fillPrintValues);
    window.addEventListener('afterprint', () => {
        document.querySelectorAll('.manual-brs-print-value').forEach((el) => el.remove());
    });
})();
