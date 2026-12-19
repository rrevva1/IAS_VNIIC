// JavaScript для страницы статистики
const statsChartInstances = [];

function getCssToken(name, fallback) {
    const val = getComputedStyle(document.documentElement).getPropertyValue(name);
    return (val && val.trim()) || fallback;
}

function getStatsChartThemeOptions() {
    const bgSurface = getCssToken('--bg-surface', '#ffffff');
    const bgElevated = getCssToken('--bg-elevated', '#ffffff');
    const borderDefault = getCssToken('--border-default', '#e2e8f0');
    const textPrimary = getCssToken('--text-primary', '#0f172a');
    const textSecondary = getCssToken('--text-secondary', '#475569');
    const textMuted = getCssToken('--text-muted', '#64748b');
    const chartLabel = getCssToken('--chart-label', textSecondary);
    const chartValue = getCssToken('--chart-value', textPrimary);
    const chartGridLine = getCssToken('--chart-grid-line', borderDefault);
    const barPrimary = getCssToken('--chart-bar-primary', '#3b82f6');
    const barPrimaryEnd = getCssToken('--chart-bar-primary-end', '#2563eb');
    const barSuccess = getCssToken('--chart-bar-success', '#22c55e');
    const barWarn = getCssToken('--chart-bar-warn', '#f59e0b');
    const barDanger = getCssToken('--chart-bar-danger', '#ef4444');
    const statusInfoFg = getCssToken('--status-info-fg', '#0ea5e9');

    return {
        colors: [barPrimary, barSuccess, barWarn, barDanger, barPrimaryEnd, statusInfoFg],
        chart: {
            backgroundColor: bgSurface,
            style: {
                fontFamily: 'inherit',
                color: textPrimary
            }
        },
        title: {
            style: {
                color: textPrimary,
                fontWeight: '600'
            }
        },
        subtitle: {
            style: {
                color: textSecondary
            }
        },
        xAxis: {
            gridLineColor: chartGridLine,
            lineColor: borderDefault,
            tickColor: borderDefault,
            labels: {
                style: {
                    color: chartLabel
                }
            },
            title: {
                style: {
                    color: textSecondary
                }
            }
        },
        yAxis: {
            gridLineColor: chartGridLine,
            lineColor: borderDefault,
            tickColor: borderDefault,
            labels: {
                style: {
                    color: chartLabel
                }
            },
            title: {
                style: {
                    color: textSecondary
                }
            }
        },
        legend: {
            itemStyle: {
                color: textSecondary,
                fontWeight: '500'
            },
            itemHoverStyle: {
                color: textPrimary
            },
            itemHiddenStyle: {
                color: textMuted
            }
        },
        tooltip: {
            backgroundColor: bgElevated,
            borderColor: borderDefault,
            style: {
                color: textPrimary
            }
        },
        plotOptions: {
            pie: {
                borderColor: bgSurface,
                dataLabels: {
                    color: chartValue,
                    style: {
                        color: chartValue,
                        textOutline: 'none'
                    }
                }
            },
            series: {
                dataLabels: {
                    color: chartValue,
                    style: {
                        color: chartValue,
                        textOutline: 'none'
                    }
                }
            }
        }
    };
}

function applyThemeToCharts() {
    if (typeof Highcharts === 'undefined') return;
    const themeOptions = getStatsChartThemeOptions();
    if (typeof Highcharts.setOptions === 'function') {
        Highcharts.setOptions(themeOptions);
    }
    statsChartInstances.forEach(chart => {
        if (chart && !chart.renderer?.forExport && typeof chart.update === 'function') {
            try {
                chart.update(themeOptions, true, false);
            } catch (e) {
                // ignore destroyed chart instances
            }
        }
    });
}

document.addEventListener('DOMContentLoaded', function() {
    // Инициализация графиков
    initCharts();
    
    // Подписка на смену темы / палитры
    document.addEventListener('ias:prefs-changed', applyThemeToCharts);
    window.addEventListener('ias:prefs-changed', applyThemeToCharts);
    
    // Инициализация фильтров
    initFilters();
    
    // Инициализация экспорта
    initExport();
    
    // Обновление статистики в реальном времени
    initRealTimeUpdates();
});

function initCharts() {
    // Инициализация графиков Highcharts
    if (typeof Highcharts !== 'undefined') {
        if (typeof Highcharts.setOptions === 'function') {
            Highcharts.setOptions(getStatsChartThemeOptions());
        }
        initTasksChart();
        initStatusChart();
        initTimelineChart();
    }
}

function initTasksChart() {
    const chartData = getChartData('tasks-chart');
    if (!chartData) return;
    const theme = getStatsChartThemeOptions();
    
    const chart = Highcharts.chart('tasks-chart', {
        colors: theme.colors,
        chart: {
            type: 'line',
            height: 400,
            backgroundColor: theme.chart.backgroundColor
        },
        title: {
            text: 'Динамика заявок по времени',
            style: theme.title.style
        },
        xAxis: Object.assign({}, theme.xAxis, {
            categories: chartData.categories,
            title: {
                text: 'Период',
                style: theme.xAxis.title.style
            }
        }),
        yAxis: Object.assign({}, theme.yAxis, {
            title: {
                text: 'Количество заявок',
                style: theme.yAxis.title.style
            }
        }),
        series: chartData.series,
        legend: Object.assign({ enabled: true }, theme.legend),
        tooltip: Object.assign({
            shared: true,
            crosshairs: true
        }, theme.tooltip),
        credits: {
            enabled: false
        }
    });
    statsChartInstances.push(chart);
}

function initStatusChart() {
    const chartData = getChartData('status-chart');
    if (!chartData) return;
    const theme = getStatsChartThemeOptions();
    
    const chart = Highcharts.chart('status-chart', {
        colors: theme.colors,
        chart: {
            type: 'pie',
            height: 400,
            backgroundColor: theme.chart.backgroundColor
        },
        title: {
            text: 'Распределение заявок по статусам',
            style: theme.title.style
        },
        plotOptions: theme.plotOptions,
        series: [{
            name: 'Заявки',
            data: chartData.data,
            size: '60%',
            innerSize: '40%',
            dataLabels: {
                enabled: true,
                format: '{point.name}: {point.y} ({point.percentage:.1f}%)',
                style: theme.plotOptions.pie.dataLabels.style
            }
        }],
        tooltip: Object.assign({
            pointFormat: '{series.name}: <b>{point.y}</b> ({point.percentage:.1f}%)'
        }, theme.tooltip),
        credits: {
            enabled: false
        }
    });
    statsChartInstances.push(chart);
}

function initTimelineChart() {
    const chartData = getChartData('timeline-chart');
    if (!chartData) return;
    const theme = getStatsChartThemeOptions();
    
    const chart = Highcharts.chart('timeline-chart', {
        colors: theme.colors,
        chart: {
            type: 'column',
            height: 400,
            backgroundColor: theme.chart.backgroundColor
        },
        title: {
            text: 'Статистика по месяцам',
            style: theme.title.style
        },
        xAxis: Object.assign({}, theme.xAxis, {
            categories: chartData.categories,
            title: {
                text: 'Месяц',
                style: theme.xAxis.title.style
            }
        }),
        yAxis: Object.assign({}, theme.yAxis, {
            title: {
                text: 'Количество заявок',
                style: theme.yAxis.title.style
            }
        }),
        series: chartData.series,
        legend: Object.assign({ enabled: true }, theme.legend),
        tooltip: Object.assign({
            shared: true
        }, theme.tooltip),
        credits: {
            enabled: false
        }
    });
    statsChartInstances.push(chart);
}

function initFilters() {
    const filterForm = document.getElementById('stats-filter-form');
    if (!filterForm) return;
    
    // Автоматическая отправка формы при изменении фильтров
    const filterInputs = filterForm.querySelectorAll('input, select');
    filterInputs.forEach(input => {
        input.addEventListener('change', function() {
            clearTimeout(this.filterTimeout);
            this.filterTimeout = setTimeout(() => {
                filterForm.submit();
            }, 500);
        });
    });
    
    // Обработка кнопки сброса фильтров
    const resetBtn = document.getElementById('reset-stats-filters');
    if (resetBtn) {
        resetBtn.addEventListener('click', function() {
            filterInputs.forEach(input => {
                if (input.type === 'text' || input.type === 'date') {
                    input.value = '';
                } else if (input.type === 'select-one') {
                    input.selectedIndex = 0;
                }
            });
            filterForm.submit();
        });
    }
}

function initExport() {
    const exportButtons = document.querySelectorAll('.export-btn');
    exportButtons.forEach(button => {
        button.addEventListener('click', function(e) {
            e.preventDefault();
            const format = this.dataset.format;
            const url = this.href;
            
            if (format) {
                exportData(format, url);
            }
        });
    });
}

function initRealTimeUpdates() {
    // Обновление статистики каждые 5 минут
    setInterval(() => {
        updateStatsCards();
    }, 300000); // 5 минут
}

function getChartData(chartId) {
    const chartElement = document.getElementById(chartId);
    if (!chartElement) return null;
    
    try {
        return JSON.parse(chartElement.dataset.chartData);
    } catch (e) {
        console.error('Ошибка парсинга данных графика:', e);
        return null;
    }
}

function updateStatsCards() {
    // Загружаем обновленные данные статистики
    fetch('/tasks/statistics-data')
        .then(response => response.json())
        .then(data => {
            updateStatCard('total-tasks', data.total);
            updateStatCard('new-tasks', data.new);
            updateStatCard('in-progress-tasks', data.inProgress);
            updateStatCard('completed-tasks', data.completed);
        })
        .catch(error => {
            console.error('Ошибка обновления статистики:', error);
        });
}

function updateStatCard(cardId, value) {
    const card = document.getElementById(cardId);
    if (card) {
        const valueElement = card.querySelector('.stat-value');
        if (valueElement) {
            // Анимация изменения значения
            const currentValue = parseInt(valueElement.textContent);
            animateValue(valueElement, currentValue, value, 1000);
        }
    }
}

function animateValue(element, start, end, duration) {
    const startTime = performance.now();
    
    function updateValue(currentTime) {
        const elapsed = currentTime - startTime;
        const progress = Math.min(elapsed / duration, 1);
        
        const current = Math.round(start + (end - start) * progress);
        element.textContent = current;
        
        if (progress < 1) {
            requestAnimationFrame(updateValue);
        }
    }
    
    requestAnimationFrame(updateValue);
}

function exportData(format, url) {
    // Показываем индикатор загрузки
    const button = event.target.closest('.export-btn');
    const originalText = button.innerHTML;
    button.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Экспорт...';
    button.disabled = true;
    
    // Создаем скрытую форму для экспорта
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = url;
    form.target = '_blank';
    
    // Добавляем параметры
    const formatInput = document.createElement('input');
    formatInput.type = 'hidden';
    formatInput.name = 'format';
    formatInput.value = format;
    form.appendChild(formatInput);
    
    // Добавляем CSRF токен
    const csrfToken = document.querySelector('meta[name="csrf-token"]');
    if (csrfToken) {
        const csrfInput = document.createElement('input');
        csrfInput.type = 'hidden';
        csrfInput.name = '_token';
        csrfInput.value = csrfToken.getAttribute('content');
        form.appendChild(csrfInput);
    }
    
    document.body.appendChild(form);
    form.submit();
    
    // Восстанавливаем кнопку через 3 секунды
    setTimeout(() => {
        button.innerHTML = originalText;
        button.disabled = false;
        document.body.removeChild(form);
    }, 3000);
}

// Функция для обновления графиков при изменении фильтров
function refreshCharts() {
    if (typeof Highcharts !== 'undefined') {
        // Перезагружаем страницу для обновления данных графиков
        window.location.reload();
    }
}

// Экспорт функций для использования в других скриптах
window.StatisticsPage = {
    refreshCharts: refreshCharts,
    updateStatsCards: updateStatsCards,
    exportData: exportData
};
