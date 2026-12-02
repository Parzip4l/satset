    <style>
        .receiving-page {
            --rcv-ink: #1f2933;
            --rcv-muted: #7b8794;
            --rcv-line: #e7ecf2;
            --rcv-soft: #f8fafc;
            --rcv-primary: #e21a1a;
        }

        .receiving-page .page-title {
            color: var(--rcv-ink);
            font-size: 1.45rem;
            font-weight: 800;
            line-height: 1.2;
            margin-bottom: .3rem;
        }

        .receiving-page .page-subtitle {
            color: var(--rcv-muted);
            margin-bottom: 0;
        }

        .receiving-actions {
            display: flex;
            flex-wrap: wrap;
            gap: .5rem;
            justify-content: flex-end;
        }

        .receiving-btn {
            border-radius: 8px;
            font-size: .84rem;
            font-weight: 800;
            min-height: 36px;
            padding: .45rem .85rem;
        }

        .info-strip,
        .receiving-filter,
        .metric-card,
        .receiving-card {
            background: #fff;
            border: 1px solid var(--rcv-line);
            border-radius: 8px;
            box-shadow: 0 8px 22px rgba(31, 41, 51, .04);
            overflow: hidden;
        }

        .info-strip {
            align-items: center;
            display: grid;
            gap: 1rem;
            grid-template-columns: 1.1fr repeat(3, minmax(0, .8fr));
            padding: 1rem;
        }

        .info-step {
            align-items: center;
            display: flex;
            gap: .75rem;
        }

        .info-step-icon,
        .metric-icon {
            align-items: center;
            border-radius: 8px;
            display: flex;
            flex: 0 0 42px;
            height: 42px;
            justify-content: center;
            width: 42px;
        }

        .info-step-title,
        .metric-label {
            color: var(--rcv-ink);
            font-size: .82rem;
            font-weight: 800;
        }

        .info-step-desc,
        .metric-hint,
        .muted-text {
            color: var(--rcv-muted);
        }

        .metric-card {
            align-items: center;
            display: flex;
            gap: .9rem;
            min-height: 86px;
            padding: 1rem;
        }

        .metric-value {
            color: var(--rcv-ink);
            font-size: 1.25rem;
            font-weight: 800;
            line-height: 1;
            margin-top: .2rem;
        }

        .receiving-filter {
            padding: 1rem;
        }

        .receiving-card-head {
            align-items: flex-start;
            border-bottom: 1px solid var(--rcv-line);
            display: flex;
            justify-content: space-between;
            gap: 1rem;
            padding: 1rem 1.1rem;
        }

        .receiving-ref {
            color: var(--rcv-ink);
            font-size: 1rem;
            font-weight: 800;
            margin-bottom: .25rem;
        }

        .receiving-meta {
            color: var(--rcv-muted);
            display: flex;
            flex-wrap: wrap;
            gap: .35rem .65rem;
            font-size: .82rem;
        }

        .receiving-summary {
            display: flex;
            flex-wrap: wrap;
            gap: .5rem;
            margin-top: .7rem;
        }

        .summary-chip {
            background: var(--rcv-soft);
            border: 1px solid var(--rcv-line);
            border-radius: 8px;
            color: #52606d;
            font-size: .78rem;
            font-weight: 800;
            padding: .38rem .6rem;
        }

        .receiving-table thead th {
            background: var(--rcv-soft);
            border-bottom: 1px solid var(--rcv-line);
            color: #394150;
            font-size: .78rem;
            font-weight: 800;
            padding: .85rem 1rem;
            white-space: nowrap;
        }

        .receiving-table tbody td {
            border-color: var(--rcv-line);
            color: #364152;
            font-size: .84rem;
            padding: .8rem 1rem;
            vertical-align: middle;
        }

        .receiving-card-footer {
            background: #fff;
            border-top: 1px solid var(--rcv-line);
            padding: 1rem 1.1rem;
        }

        .soft-badge {
            border-radius: 6px;
            font-size: .72rem;
            font-weight: 800;
            padding: .32rem .55rem;
        }

        .empty-state {
            align-items: center;
            background: #fff;
            border: 1px dashed var(--rcv-line);
            border-radius: 8px;
            color: var(--rcv-muted);
            display: flex;
            justify-content: center;
            min-height: 180px;
            text-align: center;
        }

        .receiving-modal .modal-dialog {
            max-width: min(1120px, calc(100vw - 2rem));
        }

        .receiving-modal .modal-content {
            border: 0;
            border-radius: 10px;
            box-shadow: 0 24px 70px rgba(31, 41, 51, .18);
            overflow: hidden;
        }

        .receiving-modal .modal-header {
            border-bottom: 1px solid var(--rcv-line);
            padding: 1.1rem 1.25rem;
        }

        .receiving-modal .modal-title {
            color: var(--rcv-ink);
            font-size: 1.08rem;
            font-weight: 800;
        }

        .receiving-modal .modal-body {
            background: #fff;
            padding: 1.25rem;
        }

        .receiving-modal .modal-footer {
            border-top: 1px solid var(--rcv-line);
            padding: 1rem 1.25rem;
        }

        .document-panel,
        .items-panel {
            border: 1px solid var(--rcv-line);
            border-radius: 8px;
            padding: 1rem;
            height: 100%;
        }

        .items-panel {
            background: #fff;
        }

        .items-panel-body {
            max-height: min(58vh, 620px);
            overflow-y: auto;
            padding-right: .25rem;
        }

        .form-section-title {
            color: var(--rcv-ink);
            font-size: .85rem;
            font-weight: 800;
            margin-bottom: .8rem;
            text-transform: uppercase;
        }

        .item-row {
            background: var(--rcv-soft);
            border: 1px solid var(--rcv-line);
            border-radius: 8px;
            padding: 1rem;
        }

        .item-row + .item-row {
            margin-top: .8rem;
        }

        .select2-container--bootstrap-5 .select2-selection {
            border-color: var(--rcv-line);
            border-radius: 8px;
            min-height: 42px;
        }

        .select2-container--bootstrap-5 .select2-selection--single .select2-selection__rendered {
            line-height: 2.05;
        }

        .receiving-document-table { min-width: 950px; }
        .receiving-document-table td:first-child { min-width: 250px; max-width: 330px; }
        .receiving-document-info dt { color: var(--rcv-muted); font-size: .75rem; font-weight: 500; margin-bottom: .3rem; }
        .receiving-document-info dd { color: var(--rcv-ink); font-weight: 600; overflow-wrap: anywhere; }
        .receiving-detail-toolbar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 1rem; padding: 1rem; }
        .receiving-item-search { display: flex; align-items: center; flex-wrap: wrap; gap: .65rem; width: 100%; }
        .receiving-item-search input { max-width: 420px; }
        .receiving-fill-help { width: 100%; }
        .receiving-detail-scroll { max-height: 54vh; min-height: 140px; overscroll-behavior: contain; }
        .receiving-process-table { min-width: 820px; }
        .receiving-process-table thead th { position: sticky; top: 0; z-index: 3; }
        .receiving-process-table th:first-child { position: sticky; left: 0; min-width: 260px; max-width: 360px; white-space: normal; }
        .receiving-process-table thead th:first-child { z-index: 4; }
        .receiving-process-table tbody th { background: #fff; border-color: var(--rcv-line); color: #364152; font-size: .84rem; font-weight: 400; padding: .8rem 1rem; z-index: 2; }
        .receiving-process-table td:nth-child(2) { width: 85px; }
        .receiving-process-table td:nth-child(3), .receiving-process-table td:nth-child(4) { min-width: 130px; width: 140px; }
        .receiving-process-table td:last-child { min-width: 210px; }
        .receiving-savebar { position: sticky; bottom: 0; z-index: 5; padding: .85rem 1rem; background: #fff; border: 1px solid var(--rcv-line); border-radius: 8px; box-shadow: 0 -6px 24px rgba(31, 41, 51, .07); }
        .receiving-save-controls { display: grid; grid-template-columns: minmax(160px, .75fr) minmax(190px, 1fr) auto; gap: .75rem; align-items: end; margin-top: .5rem; }
        .receiving-save-controls button { min-height: 42px; }
        .receiving-live-totals strong { color: #128747; }
        [data-receiving-line][hidden], #receivingNoResults[hidden] { display: none !important; }

        @media (max-width: 767.98px) {
            .receiving-save-controls { grid-template-columns: 1fr 1fr; }
            .receiving-save-controls button { grid-column: 1 / -1; }
            .receiving-detail-toolbar > button { width: 100%; }
            .receiving-item-search input { max-width: none; }
            .receiving-process-table th:first-child { min-width: 180px; max-width: 210px; }
            .receiving-savebar { padding: .65rem; }
            .info-strip {
                grid-template-columns: 1fr;
            }

            .receiving-actions,
            .receiving-card-head {
                flex-direction: column;
                align-items: stretch;
            }

            .receiving-modal .modal-dialog {
                max-width: calc(100vw - 1rem);
                margin: .5rem;
            }
        }
    </style>
