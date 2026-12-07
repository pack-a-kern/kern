import type { ChartConfiguration } from 'chart.js';
import { useMemo, type JSX } from 'react';

import { useTranslation } from '../../i18n';
import { formatCompact, formatDate, formatNumber } from '../../lib/format';
import { themeColor } from '../../lib/themeColor';
import { Chart } from '../Chart';

/**
 * An account's requests, a bar a day over the usage window, today last. Where its plan caps a day, the cap is a
 * dashed line across, so a day near it reads at a glance — and then a legend names both, since the line is not
 * otherwise explained.
 */
export default function UsageChart(props: {
    days: { day: string; requests: number }[];
    dailyLimit: number | null;
}): JSX.Element {
    const { t, locale } = useTranslation();
    const words = t((d) => d.pages.companiesAccount);

    const config = useMemo<ChartConfiguration>(() => {
        const ink = themeColor('--muted-foreground');
        const short = (day: string): string =>
            new Date(`${day}T00:00:00Z`).toLocaleDateString(locale, {
                day: 'numeric',
                month: 'short',
                timeZone: 'UTC',
            });
        const limited = props.dailyLimit !== null;

        return {
            type: 'bar',
            data: {
                labels: props.days.map((day) => day.day),
                datasets: [
                    {
                        type: 'bar',
                        label: words.requests,
                        data: props.days.map((day) => day.requests),
                        backgroundColor: themeColor('--info', 0.85),
                        borderRadius: 3,
                        maxBarThickness: 14,
                    },
                    ...(limited
                        ? [
                              {
                                  type: 'line' as const,
                                  label: words.dailyLimit,
                                  data: props.days.map(() => props.dailyLimit),
                                  borderColor: themeColor('--destructive', 0.7),
                                  borderWidth: 1.5,
                                  borderDash: [5, 4],
                                  pointRadius: 0,
                                  pointHoverRadius: 0,
                              },
                          ]
                        : []),
                ],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: {
                        display: limited,
                        position: 'top',
                        align: 'end',
                        labels: { color: ink, boxWidth: 10, boxHeight: 10, usePointStyle: true, font: { size: 11 } },
                    },
                    tooltip: {
                        callbacks: {
                            title: (items) => formatDate(props.days[items[0]?.dataIndex ?? 0]?.day ?? '', locale),
                            label: (item) => `${item.dataset.label ?? ''}: ${formatNumber(item.parsed.y ?? 0, locale)}`,
                        },
                    },
                },
                scales: {
                    x: {
                        grid: { display: false },
                        ticks: {
                            color: ink,
                            font: { size: 10 },
                            maxRotation: 0,
                            autoSkip: true,
                            maxTicksLimit: 8,
                            callback: (_, index) => short(props.days[index]?.day ?? ''),
                        },
                    },
                    y: {
                        beginAtZero: true,
                        border: { display: false },
                        grid: { color: themeColor('--border') },
                        ticks: {
                            color: ink,
                            font: { size: 10 },
                            precision: 0,
                            callback: (tick) => formatCompact(typeof tick === 'number' ? tick : Number(tick), locale),
                        },
                    },
                },
            },
        };
    }, [props.days, props.dailyLimit, locale, words.requests, words.dailyLimit]);

    return (
        <div className="chart-tall">
            <Chart config={config} label={words.usageChart} />
        </div>
    );
}
