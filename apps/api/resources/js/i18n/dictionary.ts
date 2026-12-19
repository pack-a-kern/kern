/**
 * The shape every locale dictionary must satisfy. Adding a string means adding it to this
 * interface once — `ro.ts` and `en.ts` (`satisfies Dictionary`) then both fail to compile until
 * the same key exists in both, which is the actual guarantee this hand-rolled setup buys over a
 * runtime-keyed library: a missing translation is a `tsc` error, not a silently-blank string in
 * production. See `docs/handoff/040-ui-foundation.md` "i18n" for why this was chosen over
 * `react-i18next`/`next-intl`.
 */
import type { AiExtractionOutcome, DocumentStage, DocumentType } from '../types/documents';
import type { PaletteName } from '../lib/palette';

export interface Dictionary {
    nav: {
        dashboard: string;
        wallet: string;
        walletAccounts: string;
        walletTransactions: string;
        documents: string;
        walletCounterparties: string;
        walletImports: string;
        walletReports: string;
        walletBanks: string;
        holdings: string;
        investments: string;
        market: string;
        rentals: string;
        analysis: string;
        taxes: string;
        legislation: string;
        spv: string;
        accountGroup: string;
        settingsSubjects: string;
        adminGroup: string;
        adminSettings: string;
        taxRules: string;
        adminUsers: string;
        adminOperations: string;
        adminJobs: string;
        adminAudit: string;
        /** The bands the sidebar groups its destinations into. */
        companies: {
            overview: string;
            search: string;
            procurement: string;
            access: string;
            reference: string;
        };
        workspaces: {
            label: string;
            taxos: string;
            companies: string;
            switchTo: string;
            /** One line under each workspace's name in the workspace menu: what it is for. */
            hints: { taxos: string; companies: string };
            /** After an address of another workspace was answered with this one's home. `{name}`: that workspace. */
            crossed: string;
        };
        sections: {
            records: string;
            law: string;
            connections: string;
            system: string;
            register: string;
            api: string;
        };
    };
    /** Shared by the companies workspace's screens (ADR 0033). */
    companies: {
        statuses: Record<string, string | undefined>;
        procurement: {
            columns: {
                date: string;
                title: string;
                authority: string;
                winners: string;
                value: string;
            };
            kinds: Record<string, string | undefined>;
            valueSuspect: string;
        };
    };
    /** The install readiness checklist (ADR 0027). */
    setup: {
        title: string;
        lede: string;
        /** The status banner: its headline by state, a one-line subtitle, and `{done} / {total}`. */
        notReady: string;
        working: string;
        ready: string;
        subBothMissing: string;
        subOneLeft: string;
        subReady: string;
        count: string;
        gateNote: string;
        readyBanner: string;
        /** Section headings and their hints. */
        requiredHeading: string;
        requiredHint: string;
        featuresHeading: string;
        featuresHint: string;
        /** A friendly name and one line per known requirement key; the raw key shows for an unknown one. */
        req: Record<string, { name: string; desc: string }>;
        /** A friendly name per known feature key; the raw key shows for an unknown one. */
        feature: Record<string, string>;
        /** For each kind of step: its pending status, its action, the busy line while it runs, the done label. */
        need: {
            law: { pending: string; import: string; importing: string; met: string };
            watch: { pending: string; import: string; importing: string; met: string };
            parameters: {
                pending: string;
                /** Busy line while the decision is read and the value proposed (`{year}`, `{value}` on `proposed`). */
                reading: string;
                /** Resting note when nothing is proposed for the active year yet. */
                waiting: string;
                /** The action, when the decisions are in the library but no value is proposed: read it from them. */
                read: string;
                /** Names what is being approved — the active year and its proposed value. */
                proposed: string;
                approve: string;
                approveAt: string;
                met: string;
            };
        };
        /** The features list once the install is ready. */
        featureAvailable: string;
        featureNotYet: string;
        featureReady: string;
        featureArrives: string;
        /** Shown in place of the actions to someone who may not run an import (no `operations.run`). */
        noPermission: string;
        loadError: string;
        empty: string;
        /** Toasts raised when an import is queued, or refused. */
        importStarted: string;
        importFailed: string;
    };
    shell: {
        appTagline: string;
        collapseSidebar: string;
        expandSidebar: string;
        changeTheme: string;
        impersonating: string;
        offline: string;
        offlineHint: string;
        backOnline: string;
        loading: string;
        refreshing: string;
        systemDownOne: string;
        systemDownMany: string;
        viewSystemStatus: string;
        impersonationStop: string;
        impersonationStopFailed: string;
        notifications: string;
        markAllRead: string;
        notificationsEmpty: string;
        notificationsEmptyHint: string;
        openNotice: string;
        notificationsFailed: string;
        queueActivity: {
            label: string;
            subtitle: string;
            idle: string;
            processing: string;
            working: string;
            attention: string;
            paused: string;
            unavailable: string;
            idleTitle: string;
            idleSub: string;
            runningFor: string;
            inProgress: string;
            queues: string;
            queuesCount: string;
            waiting: string;
            queueIdle: string;
            failedTitle: string;
            failedSub: string;
            review: string;
            refreshNote: string;
            openAllJobs: string;
        };
        /** Keyed by `resources/js/lib/palette.ts`'s registry — add a palette, `tsc` asks for these. */
        paletteNames: Record<PaletteName, string>;
        paletteDescriptions: Record<PaletteName, string>;
        languageRo: string;
        languageEn: string;
        account: string;
        signOut: string;
        noActiveSubject: string;
        manageSubjects: string;
        taxSubject: string;
        fiscalSnapshot: string;
        /** The declaration for `{year}`'s income. */
        declarationFor: string;
        /** `{date}` it is due. */
        dueOn: string;
        /** `{days}` until it is due. */
        daysLeft: string;
        dueToday: string;
        searchSubjects: string;
        chooseSubject: string;
        chooseSubjectHint: string;
        noSubjectsFound: string;
    };
    common: {
        /** Where a file is dropped or chosen (`components/FileDrop`). `{formats}`: the extensions taken. */
        fileDrop: { or: string; formats: string; formatsMany: string };
        loading: string;
        /** `CopyField`'s button, and the word it shows for a moment once the value is copied. */
        copy: string;
        copied: string;
        save: string;
        /** Dismisses a dialog that has nothing to submit — a viewer, not a form. */
        cancel: string;
        close: string;
        open: string;
        /** The destructive action's own label — never "OK", which says nothing about what happens. */
        delete: string;
        edit: string;
        deleteFailed: string;
        search: string;
        /** On a count of transactions: opens the list narrowed to them. */
        showTransactions: string;
        /** The page the server answers with when a route's permission refuses the account. */
        noAccessTitle: string;
        noAccessMessage: string;
        /** Under a screen's refusal: why, and who can change it. */
        noAccessHint: string;
        backHome: string;
        noResults: string;
        actions: string;
        /** "{count} selected" — the bulk-action trigger, shared by every table that has one. */
        /** The one wording for the one action, on every screen that offers it. */
        deleteSelected: string;
        selectedCount: string;
        /** The header checkbox's label — select-all acts on this page only. */
        selectPage: string;
    };
    /**
     * A cron expression said in words. `{minutes}`, `{hours}`, `{minute}`, `{time}`, `{day}` are
     * substituted; `days` is the seven day names, Sunday first, separated by `|` — cron counts from
     * Sunday, so the order is cron's rather than the week's as it is read locally.
     */
    cron: {
        everyMinutes: string;
        everyHours: string;
        daily: string;
        weekdays: string;
        weekends: string;
        weekly: string;
        monthly: string;
        days: string;
    };
    pagination: {
        /** `{page}` and `{total}` are substituted. Shown where numbers do not fit. */
        pageOf: string;
        nav: string;
        next: string;
        previous: string;
        morePages: string;
        /** `{first}`, `{last}`, `{total}` and `{unit}` are substituted. */
        range: string;
        rows: string;
    };
    home: {
        signIn: string;
        eyebrow: string;
        title: string;
        lead: string;
        /** Marks the cards beside the headline as made up, so no figure in them reads as anyone's. */
        example: string;
        previewDeadline: string;
        previewDeadlineDue: string;
        previewDaysLeft: string;
        previewRate: string;
        previewRateSource: string;
        previewDeposit: string;
        previewDepositInterest: string;
        featuresTitle: string;
        featuresLead: string;
        features: Record<
            'wallet' | 'statements' | 'spv' | 'taxes' | 'law' | 'approval',
            { title: string; body: string }
        >;
        securityTitle: string;
    };
    auth: {
        signInTitle: string;
        registerTitle: string;
        /** The same answer for every address, so the form never says whether one has an account. */
        registrationAnswered: string;
        mfaCodeLabel: string;
        back: string;
        emailLabel: string;
        passwordLabel: string;
        submitRegister: string;
        submitSignIn: string;
        passkeySignIn: string;
        noAccount: string;
        haveAccount: string;
        genericSignInError: string;
        genericMfaError: string;
        genericRegisterError: string;
        genericPasskeyError: string;
        passkeyCancelled: string;
        passkeyNotRecognisedTitle: string;
        passkeyNotRecognised: string;
        rateLimited: string;
        eyebrow: string;
        welcomeTitle: string;
        welcomeSubtitle: string;
        mfaEyebrow: string;
        mfaTitle: string;
        mfaSubtitle: string;
        mfaPanelTitle: string;
        mfaPanelBody: string;
        mfaVerify: string;
        useRecoveryCode: string;
        useAuthenticatorCode: string;
        recoveryCodeLabel: string;
        recoveryCodeHint: string;
        recoveryCodePlaceholder: string;
        recoveryVerify: string;
        recoveryEyebrow: string;
        recoveryTitle: string;
        recoverySubtitle: string;
        registerEyebrow: string;
        registerSubtitle: string;
        showPassword: string;
        hidePassword: string;
        orSeparator: string;
        legalNote: string;
        asideBadge: string;
        asideTitle: string;
        asideBody: string;
        asideStrongTitle: string;
        asideStrongBody: string;
        asideDeviceTitle: string;
        asideDeviceBody: string;
        asideAuditTitle: string;
        asideAuditBody: string;
        footerCopyright: string;
    };
    dashboard: {
        title: string;
        lede: string;
        /** Shown on the dashboard when the account has no taxpayer yet — the first thing to create. */
        emptyTitle: string;
        emptyBody: string;
        emptyAction: string;
        /** Three things creating a taxpayer unlocks, listed on the welcome card. */
        emptyWallet: string;
        emptyDeposits: string;
        emptyTax: string;
    };
    documentsCapture: {
        /** Shown for a queued upload that failed without the server sending its own message. */
        uploadFailedRetrying: string;
        title: string;
        intro: string;
        offlineNotice: string;
        backToInbox: string;
        addTitle: string;
        /** Shown beside the capture panel's title while the device has no connection. */
        offline: string;
        typeLabel: string;
        typeHint: string;
        processingNote: string;
        queueNote: string;
        takePhoto: string;
        chooseFiles: string;
        pickError: string;
        queueTitle: string;
        queueProcessing: string;
        queueEmpty: string;
        queueEmptyHint: string;
        retry: string;
        remove: string;
        noActiveSubject: string;
        goToDashboard: string;
        statusQueued: string;
        statusUploading: string;
        statusUploaded: string;
        statusFailed: string;
        statusRejected: string;
        statusDuplicate: string;
        duplicateNote: string;
        batchProgress: string;
        stagedHint: string;
        groupThisFile: string;
        groupedNotice: string;
        uploadCount: string;
        enhance: string;
        enhanced: string;
        enhanceFailed: string;
        stopUpload: string;
        stopUploadTitle: string;
        stopUploadHint: string;
        pageCount: string;
    };
    documentsInbox: {
        title: string;
        /** `{count}` is substituted — the card head's running total. */
        count: string;
        /** What the pager counts, e.g. "documents". */
        unit: string;
        emptyTitle: string;
        selectPage: string;
        /** `{count}` is substituted. */
        selectedCount: string;
        /** Renames every selected document whose current name is not the one its reading proposed. */
        acceptNames: string;
        /** `{count}` is substituted. */
        namesAccepted: string;
        namesFailed: string;
        /** Under a document's name while the name its reading proposed has not been taken. `{name}` is substituted. */
        proposedName: string;
        deleteSelectedTitle: string;
        deleteSelectedHint: string;
        emptyFiltered: string;
        description: string;
        newDocument: string;
        /** Shown when the list fell back to this device's cache because the server was unreachable. */
        offline: string;
        empty: string;
        loadFailed: string;
        /** How many extraction proposals on a document are still waiting on a human. */
        review: string;
        view: string;
        deleteTitle: string;
        deleteHint: string;
        deleted: string;
        noActiveSubject: string;
        goToDashboard: string;
        filters: {
            allStatuses: string;
            allTypes: string;
            everyDocument: string;
            from: string;
            received: string;
            to: string;
            needsReview: string;
            reset: string;
        };
        columns: {
            document: string;
            type: string;
            received: string;
            size: string;
            status: string;
        };
    };
    /**
     * A derivative kind's name, keyed by `DocumentObjectKind`'s value.
     *
     * Named here rather than shown as stored: `converted_csv` is a storage word, and the eight keys
     * are a closed set, so every one has a name whether or not anything writes it yet.
     */
    derivativeKind: Record<string, string>;
    documentsReview: {
        /** The panel listing what was made from a document, and the control on each row. */
        derivatives: string;
        derivativeOpen: string;
        /** Shown in place of a `proposed_fields` value that cannot be serialised for display. */
        unrenderableValue: string;
        title: string;
        description: string;
        receivedLabel: string;
        formatLabel: string;
        documentIdLabel: string;
        typeLabel: string;
        statusLabel: string;
        /** Alt text for the image preview — copy, so it belongs here rather than in the markup. */
        previewAlt: string;
        page: string;
        previewPdfTitle: string;
        back: string;
        source: string;
        quarantineNotice: string;
        rejectedNotice: string;
        loadingPreview: string;
        unsupportedPreview: string;
        /** A file shown as a card, not inline: `{type}` is its extension, upper-cased. */
        fileKind: string;
        download: string;
        /** Under a statement shown as a table, when it was cut short: `{count}` is substituted. */
        previewFirstRows: string;
        openInNewTab: string;
        proposedExtractions: string;
        proposedExtractionsHint: string;
        /** `{percent}` is substituted. */
        confidenceChip: string;
        noAutoConfirmNotice: string;
        loading: string;
        empty: string;
        nameLabel: string;
        nameHint: string;
        originalFilenameLabel: string;
        rename: string;
        actions: string;
        renameSave: string;
        renameSuggestion: string;
        renameUseSuggestion: string;
        renameFailed: string;
        renameCleared: string;
        /** While the pipeline still has the document — keyed by the in-flight `DocumentStage`s. */
        stageHint: Record<'CHECKING' | 'QUEUED' | 'PROCESSING', string>;
        aiOutcomeTitle: string;
        aiOutcomeAttemptedAt: string;
        aiOutcomeRetry: string;
        aiOutcomeRetrying: string;
        aiOutcomeRetryQueued: string;
        aiOutcomeRetryFailed: string;
        aiOutcomeRetryHint: string;
        /** Keyed by `Kern\Documents\Enums\AiExtractionOutcome`. */
        showAiReply: string;
        askedModel: string;
        rowCount: string;
        noCorrectableFields: string;
        readBy: string;
        tookSeconds: string;
        tokensUsed: string;
        aiOutcomes: Record<AiExtractionOutcome, string>;
        accept: string;
        correct: string;
        submitCorrection: string;
        cancelCorrection: string;
        addField: string;
        removeField: string;
        fieldNamePlaceholder: string;
        fieldRequired: string;
        fieldOptional: string;
        fieldValuePlaceholder: string;
        correctionHint: string;
        reviewedBy: string;
        loadMore: string;
        noActiveSubject: string;
        alreadyReviewedError: string;
        acceptError: string;
        correctError: string;
        emptyCorrectionError: string;
        /** Where a reader reported no confidence — never drawn as a bar at some default value. */
        confidenceUnreported: string;
        confidenceLabel: string;
        /** `{document}` and `{account}` are substituted. */
        currencyMismatch: string;
        /** The human step that turns a reviewed document into a wallet transaction. */
        createTransaction: string;
        createTransactionHint: string;
        /** The button, offered only once a person has accepted a reading. */
        importTransaction: string;
        importAwaitingAcceptance: string;
        /** `{count}` is substituted. */
        importBulkPending: string;
        createTransactionExisting: string;
        /** A contract becomes a rental instead of a transaction. */
        createRental: string;
        createRentalHint: string;
        rentalExisting: string;
        transactionAccount: string;
        transactionNoAccounts: string;
        transactionCurrencyHint: string;
        transactionDirection: string;
        directionOut: string;
        directionIn: string;
        transactionAmount: string;
        transactionAmountHint: string;
        transactionDate: string;
        transactionDescription: string;
        transactionCounterparty: string;
        transactionCreated: string;
        transactionFailed: string;
        historyHint: string;
        scansTitle: string;
        noScans: string;
        scannerLabel: string;
        definitionsLabel: string;
        /** Shown only where one scan result covers several of a document's files. */
        scanFilesLabel: string;
        /** Shown where a scanner answered a scan but not a version query. */
        notRecorded: string;
        scanOutcomes: Record<string, string | undefined>;
        chainTitle: string;
        noEvents: string;
        chainEvents: Record<string, string | undefined>;
    };
    /** Keyed by `Kern\Documents\Enums\DocumentStage` — what a person is told. */
    documentStage: Record<DocumentStage, string>;
    statusBadge: {
        QUARANTINE: string;
        SCANNED: string;
        PROCESSING: string;
        READY: string;
        REJECTED: string;
    };
    extractionStatus: {
        PROPOSED: string;
        REVIEWED: string;
        ACCEPTED: string;
        REJECTED: string;
    };
    extractorType: {
        NATIVE_PDF_TEXT: string;
        EXTERNAL_DOCUMENT_AI: string;
        HUMAN_CORRECTION: string;
        /** A deterministic parser written for one document layout — reproducible, unlike a model. */
        PATTERN_PARSER: string;
    };
    rejectionReason: {
        INFECTED: string;
        INVALID_MAGIC_BYTES: string;
        EXTENSION_MISMATCH: string;
        FILE_TOO_LARGE: string;
        IMAGE_PIXEL_LIMIT_EXCEEDED: string;
        UNSUPPORTED_FILE_TYPE: string;
        ENCRYPTED_PDF: string;
        TOO_MANY_PAGES: string;
        EMPTY_DOCUMENT: string;
        MALFORMED_PDF: string;
        EXTRACTION_TIMEOUT: string;
        EXTRACTION_FAILED: string;
    };
    /**
     * The extraction field names, as a person reads them.
     *
     * Keyed by the wire names `Kern\Documents\Parsing\ExtractionSchema` defines. A
     * `Record<string, string>` rather than a closed union because the schema is server-side: a new
     * field appears here as a missing translation, not a type error.
     */
    extractionField: Record<string, string>;
    /** Shown wherever a type is expected and nothing has read the document yet. */
    documentTypeUnknown: string;
    documentType: Record<DocumentType, string>;
    /** One line saying what each document type is for — shown under its name in a picker. */
    documentTypeHint: Record<DocumentType, string>;
    /**
     * A picture and the two controls that change it, for anything that can wear one — an account, a
     * taxpayer. At the root rather than under a screen because two screens share the component that
     * reads these, and none of the words was ever about users.
     */
    avatar: {
        choose: string;
        replace: string;
        remove: string;
        /** With the noun, for a menu where "Remove" alone would be ambiguous. */
        removePicture: string;
        uploading: string;
        /** Keyed by the `reason` a 422 carries — see `UploadRejectedException`. */
        reasons: Record<
            | 'infected'
            | 'scanner_unavailable'
            | 'too_large'
            | 'not_an_image'
            | 'dimensions_too_large'
            | 'undecodable'
            | 'unencodable',
            string
        >;
    };
    subjectType: {
        PF: string;
        PFA: string;
        II: string;
        IF: string;
        SRL: string;
    };
    /** Failure copy shared by every screen; keyed by `ApiError.reason` where one exists. */
    errors: {
        network: string;
        unexpected: string;
        rateLimited: string;
        /**
         * A refusal the server names with a code, translated here.
         *
         * `message` is English and written for whoever reads a log; `reason` is the machine-readable
         * half of the same answer, and the only part that can be said in a person's own language.
         * A code with no entry falls back to the server's sentence, which is still better than a
         * generic line.
         */
        reasons: Record<string, string | undefined>;
    };
    /** The dialog that asks for an authenticator code before a sensitive act. */
    stepUp: {
        title: string;
        hint: string;
        /** Shown instead of `hint` when the account has no authenticator app and confirms by password. */
        passwordHint: string;
        /** Shown under the field when the code or password did not match. */
        incorrect: string;
        code: string;
        password: string;
        confirm: string;
        cancel: string;
    };
    /**
     * What a rule's `explanationKey` renders as.
     *
     * Top level rather than under a page, because the keys belong to the rules: a figure and its reasoning
     * travel together wherever they are shown, and `/taxes/explain` will want the same strings.
     */
    taxExplanations: Record<string, string | undefined>;
    pages: {
        wallet: {
            /** Shared by all three wallet screens. */
            noSubject: string;
            loadFailed: string;
            /** The system's own name for the source every taxpayer has. Never a stored value. */
            generalSource: string;
            unknownBalance: string;
            kinds: Record<string, string | undefined>;
            frequencies: Record<string, string | undefined>;
            rateTypes: Record<string, string | undefined>;
            interestMethods: Record<string, string | undefined>;
        };
        walletOverview: {
            /** Under the total when an account's records start after money was already in it; `{date}`. */
            recordsShortFrom: string;
            /** Everything the subject holds, in one currency. An indication, never a fiscal figure. */
            netWorth: string;
            netWorthRate: string;
            netWorthDirect: string;
            /** The hero's left half: what the figure covers, and whether it is the whole of it. */
            netWorthScope: string;
            netWorthRecorded: string;
            netWorthIncomplete: string;
            /** Its right half: the allocation, and the caption above the list. */
            whereItSits: string;
            allocation: string;
            allocationOf: string;
            selectCategory: string;
            howTitle: string;
            howItWorks: string;
            howHide: string;
            netWorthPartial: string;
            /** General and cash together — what can be spent today. */
            available: string;
            general: string;
            /** Why General can read 0 while deposits were funded from it. */
            generalNote: string;
            deposits: string;
            /** `{count}` is substituted. */
            depositCount: string;
            cash: string;
            other: string;
            /** The live value of bonds and shares held. */
            investments: string;
            /** Forecast, not earned yet: what the running deposits will have produced by maturity. */
            interestAtMaturity: string;
            interestAtMaturityHint: string;
            interestReceived: string;
            interestReceivedHint: string;
            /** Lent and not yet paid back — shown beside what the subject has, never added to it. */
            owedToMe: string;
            owedToMeHint: string;
            /** The count in each card's head, and the two columns a maturity is read as. */
            activeCount: string;
            upcomingCount: string;
            principalLabel: string;
            grossInterestLabel: string;
            byBankTitle: string;
            byBankHint: string;
            noBank: string;
            /** `{count}` is substituted in `bankDeposits`. */
            bankDeposits: string;
            bankDeposit: string;
            /** `{date}` is substituted. */
            nextMaturity: string;
            /** `{amount}` is substituted. */
            plusInterest: string;
            viewAccounts: string;
            maturingTitle: string;
            maturingHint: string;
            /** What would be here, and — for maturities — that empty is good news rather than missing data. */
            /** The four things somebody opens the dashboard to start. */
            quickTitle: string;
            quickHint: string;
            quickUpload: string;
            quickTransaction: string;
            quickAssess: string;
            quickSpv: string;
            /** The published BNR line: its controls, its footer reading, and what it says with no data. */
            fxTitle: string;
            fxHint: string;
            fxWindow: string;
            fxLatest: string;
            fxEmpty: string;
            fxEmptyHint: string;
            noDepositsHint: string;
            nothingMaturing: string;
            nothingMaturingHint: string;
            offers: {
                title: string;
                available: string;
                availableOne: string;
                open: string;
                daysLeft: string;
                oneDayLeft: string;
                lastDay: string;
                issued: string;
                issues: string;
                issuesOne: string;
                term: string;
                termHead: string;
                bond: string;
                coupon: string;
                all: string;
            };
            noDeposits: string;
        };
        walletCounterparties: {
            /** The category filter beside the search: every payee, whatever it was answered. */
            allCategories: string;
            /** Its group for the categories either direction can have, after money in and money out. */
            eitherWay: string;
            manageTags: string;
            editHint: string;
            forget: string;
            forgetTitle: string;
            /** Every payee, from the card's head rather than a selection. */
            forgetAll: string;
            forgetAllTitle: string;
            forgetHint: string;
            forgotten: string;
            willReplace: string;
            title: string;
            description: string;
            search: string;
            party: string;
            rows: string;
            moneyIn: string;
            moneyOut: string;
            undecided: string;
            merge: string;
            mergeTitle: string;
            mergeHint: string;
            survivingName: string;
            survivingHelp: string;
            merged: string;
            category: string;
            tags: string;
            ruleSaved: string;
            saveFailed: string;
            empty: string;
            emptyHint: string;
            loadFailed: string;
            unit: string;
        };
        /** The market of `kern/investments` and one instrument on it (ADR 0025 §11). */
        market: {
            title: string;
            description: string;
            search: string;
            kind: string;
            allKinds: string;
            status: string;
            kinds: Record<'GOVERNMENT_BOND' | 'MUNICIPAL_BOND' | 'CORPORATE_BOND' | 'SHARE' | 'CRYPTO', string>;
            statuses: Record<'ON_OFFER' | 'ACTIVE' | 'MATURED' | 'DELISTED', string>;
            columns: { name: string; kind: string; rate: string; maturity: string; price: string };
            none: string;
            failed: string;
            /** `{price}` in percent of the face value. */
            ofFace: string;
            /** The list's card, under the page's own title. */
            listTitle: string;
            /** The kinds' tabs: every kind, then each by its plural. */
            all: string;
            kindsPlural: Record<'GOVERNMENT_BOND' | 'MUNICIPAL_BOND' | 'CORPORATE_BOND' | 'SHARE' | 'CRYPTO', string>;
            /** The Fidelis/Tezaur filter, offered for government bonds. */
            programme: string;
            allProgrammes: string;
            clearFilters: string;
            /** What the pager counts. */
            unit: string;
            /** Under a price: the day it was traded at. */
            priceOn: string;
            /** Under a coin's name: `{rank}`, its place by market value. */
            rank: string;
            /** A coin not among those listed, found on CoinGecko and added; and the credit its data asks for. */
            coingecko: {
                attribution: string;
                /** Under a crypto search: the top coins are listed, CoinGecko knows the rest. */
                prompt: string;
                /** `{query}` is the market's search. */
                find: string;
                none: string;
                add: string;
                open: string;
                addFailed: string;
            };
        };
        instrument: {
            back: string;
            isin: string;
            symbol: string;
            code: string;
            currency: string;
            faceValue: string;
            rate: string;
            issued: string;
            matures: string;
            /** `{value}`, `{count}` */
            subscribed: string;
            payouts: string;
            payoutKinds: Record<'COUPON' | 'PRINCIPAL' | 'DIVIDEND', string>;
            paid: string;
            announced: string;
            perUnit: string;
            prices: string;
            noPrices: string;
            failed: string;
            /** The label beside how much was subscribed. */
            subscriptions: string;
            /** The first card's button that opens the payments; `{count}` how many. */
            showPayouts: string;
            /** The latest price's tile, and the day it was traded at (`{date}`). */
            price: string;
            priceOn: string;
            /** A bond with no price yet. */
            notTraded: string;
            /** A share's dividends and a bond's next payment, each with its day (`{date}`). */
            lastDividend: string;
            nextDividend: string;
            nextPayment: string;
            paidOn: string;
            paysOn: string;
            exOn: string;
            /** A share's figures from its BVB page: `{value}` the P/BV, `{year}`/`{amount}` the last dividend. */
            marketCap: string;
            priceEarnings: string;
            priceBook: string;
            dividendYield: string;
            dividendOf: string;
            earningsPerShare: string;
            range52: string;
            sharesTotal: string;
            shareCapital: string;
            tradingSince: string;
            /** A bond's figures from its BVB page: `{value}` its coupon there, `{bid}`/`{ask}` the best prices. */
            yieldToMaturity: string;
            atCurrentPrice: string;
            bvbCoupon: string;
            bidAsk: string;
            bidAskValue: string;
            unitsIssued: string;
            issueValue: string;
            /** A government bond's order, and the link that opens it among the laws. */
            order: string;
            openOrder: string;
            /** A listed instrument's own page on BVB, and the link that opens it in a new tab. */
            bvb: string;
            openOnBvb: string;
            /** A coin's: its short name, its place by market value (`#{rank}`), and its page on CoinGecko. */
            ticker: string;
            rank: string;
            volume24h: string;
            range24h: string;
            allTimeHigh: string;
            fromHigh: string;
            supply: string;
            supplyOf: string;
            noMaxSupply: string;
            coingecko: string;
            openOnCoingecko: string;
            /** A coupon's period. */
            period: string;
            /** A bond's coupons, as its prospectus lays them out. */
            couponNumber: string;
            couponRate: string;
            recordDate: string;
            paymentDate: string;
            close: string;
            /** The price chart's ranges, by months, and the select's name. */
            /** In months; `1d` and `7d` — a coin's, priced by the hour — in days. */
            windows: Record<'1d' | '7d' | '1' | '3' | '12' | '60', string>;
            window: string;
            /** A share's issuer, as BVB last showed it: `{date}` the day read, or the day the structure is as of; `{count}` shares. */
            profile: {
                title: string;
                /** A bond's card: no issuer, only its page on BVB. */
                titleBond: string;
                neverBond: string;
                /** The same, for someone who may not read BVB: the button is not theirs to press. */
                neverHintReader: string;
                neverHintBond: string;
                refresh: string;
                tooOften: string;
                readAt: string;
                never: string;
                neverHint: string;
                shareholders: string;
                shareholdersAsOf: string;
                noShareholders: string;
                shares: string;
                meetings: string;
                noMeetings: string;
                upcoming: string;
                financialCalendar: string;
                noFinancialEvents: string;
            };
        };
        /** A person's bonds and shares, each purchase on its own. */
        holdings: {
            title: string;
            description: string;
            add: string;
            sell: string;
            none: string;
            emptyHint: string;
            unit: string;
            loadFailed: string;
            open: string;
            sold: string;
            /** The positions' card, its empty sold tab, a position's purchases (`{count}`) and the button that opens them. */
            listTitle: string;
            noneSold: string;
            purchases: string;
            showPurchases: string;
            /** A purchase's and a sale's day (`{date}`), what a position has paid in and a purchase's fees (`{amount}`). */
            boughtOn: string;
            soldOn: string;
            received: string;
            fees: string;
            /** Under a position's units: its weighted average price (`{price}`); the purchases dialog's line. */
            atAverage: string;
            purchasesHint: string;
            columns: {
                instrument: string;
                units: string;
                price: string;
                bought: string;
                sold: string;
                cost: string;
                value: string;
                proceeds: string;
                result: string;
            };
            /** `{date}` */
            pricedOn: string;
            pricedAt: string;
            atFace: string;
            /** `{amount}` */
            withheld: string;
            heldAt: Record<'TREASURY' | 'BANK' | 'BROKER' | 'EXCHANGE', string>;
            form: {
                instrument: string;
                instrumentSearch: string;
                noMatch: string;
                /** The instrument select's empty field, and what its menu says before two characters are typed. */
                instrumentChoose: string;
                typeToSearch: string;
                units: string;
                pricePerUnit: string;
                pricePerUnitHint: string;
                boughtOn: string;
                soldOn: string;
                /** The sale's units: how many the place holds (`{units}`), and which go first (`{place}`). */
                unitsHeld: string;
                saleOrder: string;
                fees: string;
                heldAt: string;
                /** The account whose money paid for the purchase, and its optional empty state. */
                fundingAccount: string;
                fundingAccountHint: string;
                fundingAccountNone: string;
                save: string;
                cancel: string;
            };
            added: string;
            soldDone: string;
            /** A purchase corrected: its dialog's title and note, and what is said once it is saved. */
            editTitle: string;
            editHint: string;
            edited: string;
            /** The lock a purchase shows instead of its edit button, once something was computed from it. */
            locked: string;
            /** A purchase taken back: the confirmation's title and what it removes, and what is said once it is gone. */
            deleteTitle: string;
            deleteHint: string;
            deleted: string;
            refusals: Record<string, string>;
            failed: string;
        };
        walletReports: {
            date: string;
            amount: string;
            tabMonths: string;
            tabLargest: string;
            colTxs: string;
            colTop: string;
            exportReport: string;
            exportMonths: string;
            exportBreakdown: string;
            exportMovement: string;
            exportLargest: string;
            versusPrevious: string;
            retained: string;
            needAttention: string;
            transactions: string;
            flowBoth: string;
            flowNet: string;
            spend: string;
            currencies: string;
            mainCurrency: string;
            ofActivity: string;
            dataQuality: string;
            cleanCount: string;
            reviewCount: string;
            clean: string;
            yearByMonth: string;
            yearByMonthHint: string;
            month: string;
            monthlySpend: string;
            breakdown: string;
            breakdownHint: string;
            tabCategory: string;
            tabTag: string;
            tabMerchant: string;
            totalExpenses: string;
            movement: string;
            movementHint: string;
            tabBank: string;
            tabCurrency: string;
            tabAccount: string;
            source: string;
            currency: string;
            completeness: string;
            duplicatesNote: string;
            cashFlow: string;
            cashFlowHint: string;
            composition: string;
            compositionHint: string;
            attention: string;
            attentionHint: string;
            needsTreatment: string;
            possibleDuplicates: string;
            allClear: string;
            largest: string;
            largestHint: string;
            net: string;
            topCategory: string;
            lastTwelve: string;
            noCounterparty: string;
            title: string;
            description: string;
            noBank: string;
            untagged: string;
            moneyIn: string;
            moneyOut: string;
            empty: string;
            loadFailed: string;
            openMonth: string;
            backToYear: string;
            monthGlance: string;
            vsLastMonth: string;
            projected: string;
            perDay: string;
            biggestDay: string;
            dayProgress: string;
            cameFrom: string;
            cameFromHint: string;
            wentTo: string;
            wentToHint: string;
            dailySpend: string;
            dailySpendHint: string;
            showMore: string;
            showLess: string;
            payees: string;
            payeesHint: string;
            paidTo: string;
            receivedFrom: string;
            colPayee: string;
            colTags: string;
            colShare: string;
            payeesUnit: string;
        };
        walletBanks: {
            title: string;
            description: string;
            panelHint: string;
            banksTile: string;
            transactionsTile: string;
            linkedTile: string;
            /** `{count}` is the number of transactions with no bank. */
            linkedSub: string;
            currenciesTile: string;
            bank: string;
            colTxs: string;
            accounts: string;
            firstSeen: string;
            lastSeen: string;
            activity: string;
            noBank: string;
            noBankHint: string;
            /** `{share}` is substituted. */
            ofTransactions: string;
            empty: string;
            loadFailed: string;
        };
        walletImports: {
            title: string;
            description: string;
            start: string;
            /** Removing an import that never became transactions. One that did is undone instead. */
            delete: string;
            deleteSelectedTitle: string;
            deletedCount: string;
            table: {
                statement: string;
                kind: string;
                state: string;
                noBank: string;
            };
            losesImports: string;
            losesTransactions: string;
            losesFiles: string;
            deleteTitle: string;
            deleteHint: string;
            deleted: string;
            opening: string;
            working: string;
            /** What the pager counts, in lower case — see every other listing. */
            unit: string;
            historyTitle: string;
            historyHint: string;
            empty: string;
            steps: { progress: string; file: string; columns: string; review: string; done: string };
            /** The screen shown instead of the review while the model is still suggesting. */
            /** A model call's failure code, in words. Keyed by the code the server stores. */
            aiReasons: Record<string, string | undefined>;
            suggesting: {
                title: string;
                hint: string;
                preparing: string;
                /** `{done}` and `{expected}` are substituted. */
                progress: string;
                progressLabel: string;
                transactions: string;
                counterparties: string;
                answered: string;
                rules: string;
                why: string;
                skip: string;
            };
            file: {
                startCount: string;
                batch: string;
                queued: string;
                waiting: string;
                openOne: string;
                next: string;
                choose: string;
                drop: string;
                tipsTitle: string;
                tips: Record<'export' | 'asIs' | 'review', { title: string; body: string }>;
                chosenTitle: string;
                oneFile: string;
                files: string;
                none: string;
                uploading: string;
                reading: string;
            };
            columns: {
                /** Reads the file again and asks for the form again — no re-upload. */
                askAgainFailed: string;
                notApplied: string;
                askAgain: string;
                title: string;
                hint: string;
                /** Reopening the form from the review, which is also how a person sees what matched what. */
                change: string;
                /** Heading for the plain list of where each field was read from. */
                summary: string;
                /** The three headings the read-from summary groups its fields under. */
                groupTransaction: string;
                groupCounterparty: string;
                groupText: string;
                /** One transaction per line, or a line followed by its own detail lines. */
                layout: string;
                layoutRow: string;
                layoutBlock: string;
                date: string;
                dateFormat: string;
                amountMode: string;
                signed: string;
                debitCredit: string;
                amount: string;
                debit: string;
                credit: string;
                decimal: string;
                currency: string;
                currencyHint: string;
                bank: string;
                bankHint: string;
                /** Beside the bank when it was guessed, by where the guess came from. */
                bankFromIban: string;
                bankFromAi: string;
                bankFromLayout: string;
                /** Above the form when the file's layout is a known one, which filled the form in. */
                layoutRecognised: string;
                /** The own-money box: what it is about, and `{lines}` — the layout's own words for those lines. */
                ownMoney: string;
                ownMoneyImport: string;
                ownMoneyHint: string;
                description: string;
                counterparty: string;
                /** Asked per direction: a statement names the two sides of a payment differently. */
                counterpartyOut: string;
                counterpartyIn: string;
                reference: string;
                referenceOut: string;
                referenceIn: string;
                chainHint: string;
                /** The picker at the end of a chip row, and what a chip's remove button is called. */
                addPlace: string;
                /** Shown once the ceiling is reached, with `:max` replaced by the number. */
                placesFull: string;
                removePlace: string;
                /** Shown in a chip row with nothing in it yet. */
                noPlace: string;
                /** Why description takes several places, and that they are joined rather than tried in turn. */
                descriptionHint: string;
                referenceHint: string;
                thenSeparator: string;
                bankRequired: string;
                currencyRequired: string;
                dropLines: string;
                dropLinesHint: string;
                identityLabels: string;
                identityLabelsHint: string;
                bankLines: string;
                bankLinesHint: string;
                counterpartyEndsAt: string;
                counterpartyEndsAtHint: string;
                removeHint: string;
                /** Why no form was suggested — each one has a different fix. */
                suggestionNoRoom: string;
                suggestionUnavailable: string;
                /** `{reason}` is substituted, in words — see `aiReasons`. */
                suggestionFailed: string;
                none: string;
                /** The raw grid, kept as the secondary view behind the rebuilt one. */
                raw: string;
                /** The first transactions, rebuilt by the server from the choices so far. */
                rebuilt: string;
                rebuiltHint: string;
                rebuiltEmpty: string;
                /** `{folded}` and `{skipped}` are substituted. */
                rebuiltCounts: string;
                /** The model's own reply, shown so a wrong form can be checked against it. */
                aiAnswer: string;
                aiAnswerHint: string;
                /** The PDF was converted to CSV by the provider. `{pipeline}` and `{seconds}` are substituted. */
                converted: string;
                /** `{warning}` is the converter's own sentence. */
                convertedWarning: string;
                apply: string;
            };
            review: {
                /** Asks again only about rows still without a category; edits are kept. */
                askAgain: string;
                title: string;
                hint: string;
                statTransactions: string;
                statDuplicates: string;
                fileLine: string;
                answeredOf: string;
                statAnswered: string;
                /** `{done}` and `{expected}` are substituted. */
                aiWaiting: string;
                /** `{rows}` is substituted. */
                aiDone: string;
                /** `{rows}`, `{failed}`, `{calls}`, `{reasons}` and `{missing}` are substituted. */
                aiPartial: string;
                /** `{reason}` is substituted. */
                aiRoundFailed: string;
                /** Said where a round would be reported, when classification is switched off. */
                aiOff: string;
                aiUnavailable: string;
                aiNothing: string;
                aiCalls: string;
                /** `{number}` is substituted. */
                aiCall: string;
                aiSent: string;
                aiReply: string;
                /** `{reason}` is substituted. */
                aiFailed: string;
                all: string;
                new: string;
                duplicates: string;
                unanswered: string;
                duplicate: string;
                fromRule: string;
                fromAi: string;
                /** A line the statement's layout already answered — a top-up from the taxpayer's own card. */
                fromLayout: string;
                /** `{count}` is substituted. */
                selected: string;
                setCategory: string;
                exclude: string;
                include: string;
                /** `{count}` is substituted. */
                commit: string;
                importing: string;
            };
            /** The optional payee-cleaning step before the model round. */
            payees: {
                title: string;
                /** Short title for the step rail. */
                step: string;
                hint: string;
                /** The one-line lead above the choice. */
                lead: string;
                question: string;
                clean: string;
                continue: string;
                cleaning: string;
                /** The line under "Cleaning…", while a pass runs. */
                cleaningHint: string;
                /** `{done}` and `{total}` are substituted. */
                cleaningProgress: string;
                progressLabel: string;
                failed: string;
                retry: string;
                /** Toast title shown when a cleaning pass finishes. */
                tidiedTitle: string;
                /** Toast line when names changed; `{changed}` and `{total}` are substituted. */
                tidiedSome: string;
                /** Toast line when every name was already canonical. */
                tidiedNone: string;
            };
            categorize: {
                title: string;
                /** Short title for the step rail. */
                step: string;
                hint: string;
                question: string;
                /** The one-line lead above the two choices. */
                lead: string;
                /** The "one answer per payee" option and its note. */
                byPayee: string;
                byPayeeHint: string;
                /** The "look at each transaction" option and its note. */
                byTransaction: string;
                byTransactionHint: string;
            };
            done: {
                title: string;
                /** `{imported}` and `{duplicates}` are substituted. */
                summary: string;
                viewTransactions: string;
                /** The two figures on the finished panel, and the line under them. */
                imported: string;
                skipped: string;
                skippedHint: string;
            };
            /** `{count}` is substituted. */
            failedPartial: string;
            failed: string;
            /** Reads the stored file again, for a failure a retry can cure. */
            readAgain: string;
            /** By `StatementImportStatus`. */
            status: Record<string, string | undefined>;
        };
        walletAccounts: {
            title: string;
            description: string;
            edit: string;
            saved: string;
            columns: {
                account: string;
                amount: string;
                interest: string;
                maturity: string;
                status: string;
            };
            add: string;
            unit: string;
            /** The type filter's "everything" choice. */
            allTypes: string;
            /** When the type filter matches no source. */
            noMatches: string;
            emptyTitle: string;
            emptyHint: string;
            deleteSelectedHint: string;
            addHint: string;
            added: string;
            addFailed: string;
            form: {
                displayName: string;
                displayNameHint: string;
                kind: string;
                currency: string;
                /** What a cash holding is worth — the source's whole value. */
                holdingAmount: string;
                holdingAmountHint: string;
                /** A deposit's own start date — the day interest begins accruing. */
                startsAt: string;
            };
            deleteTitle: string;
            deleteHint: string;
            deleted: string;
        };
        walletDeposits: {
            columns: {
                maturity: string;
                status: string;
            };
            matured: string;
            /** A deposit that matured and was settled — its money is back in the funding account. */
            closed: string;
            daysLeft: string;
            totalDays: string;
            /** `{months}` is substituted: a deposit's term, as a chip. */
            termMonths: string;
            /** The bar under a running deposit's maturity: how much of its term has gone. */
            progress: string;
            running: string;
            /** `{date}` is substituted: the day a deposit started. */
            startedOn: string;
            /** `{amount}` is substituted: interest already paid, net. */
            receivedSoFar: string;
            noRate: string;
            notComputed: string;
            /** Adding many deposits at once, from a CSV, inside the add-deposit dialog. */
            csv: {
                modeOne: string;
                modeCsv: string;
                drop: string;
                choose: string;
                fileHint: string;
                separator: string;
                separatorComma: string;
                separatorSemicolon: string;
                columnsTitle: string;
                columnsHint: string;
                /** A column left unnamed: the field below applies to every deposit. */
                sameForAll: string;
                termMonths: string;
                line: string;
                ready: string;
                /** `{cell}` is substituted: the file's own text that could not be read. */
                unreadable: string;
                missing: string;
                reading: string;
                readFailed: string;
                pickColumns: string;
                /** `{count}` is substituted. */
                submit: string;
                /** `{count}` is substituted. */
                added: string;
                refused: string;
            };
            form: {
                principal: string;
                principalHint: string;
                /** Which source the deposit's money came out of — the movement that keeps totals honest. */
                fundingAccount: string;
                fundingAccountHint: string;
                fundingAccountNone: string;
                bank: string;
                bankHint: string;
                bankPlaceholder: string;
                bankEmpty: string;
                currency: string;
                /** The length a deposit is bought as; the maturity date is derived from it. */
                term: string;
                termMonths: string;
                termOneMonth: string;
                termSearch: string;
                termHint: string;
                maturityAt: string;
                maturityCalculated: string;
                maturityPending: string;
                /** Added to the hint when the term ends on a weekend. */
                maturityMoved: string;
                annualRate: string;
                annualRateHint: string;
                rateType: string;
                interestMethod: string;
                paymentFrequency: string;
                /** Under a field fixed because interest computed from it is already on the ledger. */
                lockedAfterInterest: string;
                /** At the top of a closed deposit, whose form is read-only. */
                closedNotice: string;
            };
        };
        walletTransactions: {
            /** The bulk menu's payee and category changes; `{count}` the rows, `{done}` those changed. */
            bulk: {
                changePayee: string;
                changeCategory: string;
                changeTags: string;
                tagsTitle: string;
                tagsHint: string;
                /** The two boxes of the tags dialog. */
                tagsAdd: string;
                tagsRemove: string;
                payeeTitle: string;
                categoryTitle: string;
                payeeHint: string;
                categoryHint: string;
                payeeEmpty: string;
                apply: string;
                applying: string;
                done: string;
                stopped: string;
            };
            classify: {
                category: string;
                country: string;
                /** The filter that turns the list into a worklist. */
                unclassified: string;
                allStatuses: string;
                /** The empty option on the form: recording now, answering from the worklist later. */
                later: string;
            };
            /** In the dialog of a transaction a deposit produced — its funding, interest or settlement. */
            systemNotice: string;
            /** Under the disabled account select when editing. */
            accountLocked: string;
            /** Lookalike transactions, gathered for a person to merge or keep — never refused at import. */
            duplicates: {
                /** The second view, beside `toolbar.ledger`. It was an option in the status filter,
                 *  which hid that it replaces the table and ignores every filter. */
                filter: string;
                /** `{count}` is substituted. */
                groupTitle: string;
                hint: string;
                merge: string;
                keep: string;
                /** Marks the row a merge would keep. */
                survivor: string;
                hasDocument: string;
                merged: string;
                kept: string;
                empty: string;
                failed: string;
                /** `{count}` is substituted. */
                mergeConfirmTitle: string;
                mergeConfirmHint: string;
            };
            /** Labels for `config/reference/tax_categories.php`. A code with no label renders as the code. */
            /** Narrowing the ledger: bank, tag, currency, direction, an amount range and a date range. */
            filters: {
                labelDates: string;
                remove: string;
                allBanks: string;
                allTags: string;
                /** What each control in the filter card is labelled. */
                labelAccount: string;
                /** A row's payee, clicked: `{payee}` is substituted. */
                onlyPayee: string;
                /** A row's date, clicked: `{date}` is substituted. */
                onlyDay: string;
                labelBank: string;
                labelTag: string;
                labelDirection: string;
                labelStatus: string;
                labelCurrency: string;
                allCurrencies: string;
                labelAmount: string;
                /** The amount picker with nothing chosen. */
                anyAmount: string;
                /** A range open at one end, and one closed at both. `{amount}`, `{min}`, `{max}` are substituted. */
                amountUpTo: string;
                amountFrom: string;
                amountBetween: string;
                /** The two boxes, as their placeholders and accessible names. */
                amountMin: string;
                amountMax: string;
                /** Under the picker while no currency is chosen: it compares each row in its own. */
                amountAnyCurrency: string;
                /** The range's first box holds more than its second. */
                amountUpsideDown: string;
                amountApply: string;
                amountClear: string;
                /** A histogram bar's title. `{range}` and `{count}` are substituted. */
                amountBar: string;
                counterparty: string;
                allDirections: string;
                directionIn: string;
                directionOut: string;
                from: string;
                to: string;
                reset: string;
            };
            /** The bank's own line a transaction was imported from, opened from the row. */
            statementLine: {
                /** The row's link to it. `{row}` is substituted. */
                open: string;
                title: string;
                /** Under the title: where in which file. `{row}` is substituted. */
                row: string;
                description: string;
                counterparty: string;
                reference: string;
                openDocument: string;
            };
            /**
             * Money taken out of an investments account into another of the taxpayer's — dividends
             * withdrawn from the broker to the bank. Two rows, each naming the other.
             */
            move: {
                /** The row's button and the bulk menu's item. */
                action: string;
                title: string;
                /** Under the title. `{account}` is the account the money leaves. */
                hint: string;
                to: string;
                amount: string;
                /** Under the amount, when several rows were ticked: what they come to. `{count}` is substituted. */
                amountTicked: string;
                date: string;
                submit: string;
                moving: string;
                moved: string;
                /** No account here takes this currency. `{currency}` is substituted. */
                noDestination: string;
                /** On a moved row: where the money went, or came from. `{account}` is substituted. */
                movedTo: string;
                movedOn: string;
                undo: string;
                undone: string;
                movedFrom: string;
                /** Asked before deleting one half: both go. */
                deleteBoth: string;
                /** Ticked rows that cannot be moved together. */
                notTogether: string;
            };
            /** A person's own labels — never a tax vocabulary. */
            tags: {
                label: string;
                hint: string;
                placeholder: string;
                manage: string;
                manageHint: string;
                rename: string;
                mergeConfirm: string;
                /** `{count}` tags are being folded into one. */
                mergeManyHint: string;
                keepName: string;
                empty: string;
                renamed: string;
                merged: string;
                deleted: string;
                failed: string;
                deleteTitle: string;
                deleteHint: string;
            };
            bank: {
                label: string;
                hint: string;
                none: string;
                /** After a bank that has closed or merged, in a list that includes those. */
                closed: string;
            };
            categories: Record<string, string | undefined>;
            deleteTitle: string;
            deleteHint: string;
            deleted: string;
            title: string;
            description: string;
            allAccounts: string;
            columns: {
                date: string;
                /** The account, with the bank beneath it: both answer "where". */
                account: string;
                description: string;
                /** Who the money went to or came from — its own column since the description cell
                 *  held four stacked things and no header said which was which. */
                counterparty: string;
                amount: string;
                status: string;
            };
            /** The two rows of the toolbar, each named by what its controls do. */
            toolbar: {
                filter: string;
                /** The first view: the ledger itself, beside `duplicates.filter`. */
                ledger: string;
            };
            add: string;
            unit: string;
            deleteSelectedHint: string;
            emptyTitle: string;
            emptyHint: string;
            addHint: string;
            added: string;
            saved: string;
            saveFailed: string;
            addFailed: string;
            form: {
                account: string;
                amount: string;
                amountHint: string;
                currency: string;
                bookedAt: string;
                description: string;
                counterparty: string;
                /** Announced to a screen reader when matches appear. `{count}` is substituted. */
                counterpartyMatches: string;
                counterpartyHint: string;
            };
        };
        rentals: {
            title: string;
            description: string;
            add: string;
            addHint: string;
            edit: string;
            editHint: string;
            changeRent: string;
            changeRentHint: string;
            end: string;
            endHint: string;
            emptyTitle: string;
            emptyHint: string;
            added: string;
            saved: string;
            deleted: string;
            rentChanged: string;
            ended: string;
            saveFailed: string;
            deleteTitle: string;
            deleteHint: string;
            /** `{year}` is substituted in `owed`. */
            /** The row's own verbs — short, because the dialog each one opens says the rest. */
            actions: { rent: string; end: string };
            columns: { property: string; tenant: string; rent: string; period: string; owed: string; status: string };
            openEnded: string;
            active: string;
            endedStatus: string;
            /** `{percent}` is substituted. */
            share: string;
            fromContract: string;
            propertyTypes: Record<string, string | undefined>;
            tenantTypes: Record<string, string | undefined>;
            form: {
                propertyType: string;
                address: string;
                ownershipPercent: string;
                ownershipPercentHint: string;
                tenantType: string;
                tenantName: string;
                startDate: string;
                endDate: string;
                endDateHint: string;
                currency: string;
                rent: string;
                rentHint: string;
                paymentFrequency: string;
                termsLocked: string;
                effectiveFrom: string;
            };
        };
        taxes: {
            thresholdReached: string;
            /** The one card holding every tax, and the count in its head. */
            /** The two files a year can be downloaded as. */
            /** The icon-only trigger's label, since its name is a picture. */
            actionsMenu: string;
            exportFigures: string;
            exportEvidence: string;
            /** The one act the assessment's state allows, and why there is none when there is none. */
            markFinal: string;
            unlock: string;
            finalHint: string;
            yearStillOpen: string;
            breakdownTitle: string;
            breakdownHint: string;
            quotaDeducted: string;
            title: string;
            description: string;
            assess: string;
            assessing: string;
            computedAt: string;
            loadingSaved: string;
            /** The screen with nothing on it yet: what is absent, and what pressing the button will give. */
            emptyTitle: string;
            emptyHint: string;
            /** The empty-state detective: the case-file kicker, the idle lines it cycles, and the
             * one line it says when the action is hovered or focused. */
            mascotKicker: string;
            mascotBubbleOne: string;
            mascotBubbleTwo: string;
            mascotBubbleThree: string;
            mascotHover: string;
            draftHint: string;
            /** How many rule outputs the year produced, and the heading over the ring. */
            rulesApplied: string;
            totalOwedLabel: string;
            incomeAssessed: string;
            assessmentStatus: string;
            statusDraft: string;
            statusFinal: string;
            /** A component's own income and base, inside a tax group — "Your income", "Taxed on". */
            componentDue: string;
            /** A contribution whose income stayed under its first threshold, as a badge. */
            belowThreshold: string;
            nothingDue: string;
            amountDue: string;
            /** The fold holding the lines that checked and found nothing. */
            otherRules: string;
            /** The card beside the breakdown: what the year comes to, and the return and day it is paid by. */
            payment: {
                title: string;
                nothing: string;
                passed: string;
                together: string;
            };
            componentIncome: string;
            componentBase: string;
            /** The health contribution's line on everything but independent income, which it counts as one. */
            componentCassOtherIncome: string;
            sources: {
                title: string;
                hint: string;
                paidBy: string;
                kind: string;
                count: string;
                amount: string;
                total: string;
                payments: string;
                paymentsOne: string;
                noPayer: string;
                /** A counted payment whose transaction was edited or deleted after the year was calculated. */
                notInLedger: string;
                recalculate: string;
                failed: string;
            };
            nothingOwed: string;
            /** A tax's name in the reader's language; the code is the fallback, never the label. */
            taxCasTitle: string;
            taxCassTitle: string;
            taxIncomeTaxTitle: string;
            /** What a figure here does not yet account for, each of which changes what is owed. */
            beforeFinalising: string;
            /** A check's own heading; the caveat below it is the reason it matters. */
            checkExpensesTitle: string;
            checkCategoriesTitle: string;
            checkFilingTitle: string;
            caveatExpenses: string;
            caveatCategorisation: string;
            caveatNotFiling: string;
        };
        legislation: {
            title: string;
            description: string;
            searchPlaceholder: string;
            search: string;
            /** The search card's own heading, above the field. */
            searchTitle: string;
            /** The lede where the laws are searched by meaning as well as by words is `description`; this one where by words alone. */
            descriptionWords: string;
            /** Under the search card's heading: what its filters narrow. */
            searchScope: string;
            asOf: string;
            asOfHint: string;
            /** Leaves a search's answer for the laws list. */
            backToLaws: string;
            /** Said over a search's answer while a filter narrows the laws it looked in. */
            searchScoped: string;
            /** Shown before any search has been run. */
            empty: string;
            searchFailed: string;
            forbidden: string;
            /** Results whose effective dates cover the searched date. */
            confirmed: string;
            confirmedHint: string;
            /** Results with no effective dates at all — most of this corpus. */
            dateUnknown: string;
            dateUnknownHint: string;
            resultCount: string;
            effectiveFrom: string;
            effectiveUntil: string;
            published: string;
            chunkOf: string;
            /** How a hit scored, split into its lexical and semantic halves. */
            matchedBy: string;
            byWords: string;
            byMeaning: string;
            /** Opens the law a hit is in, at the date searched. */
            openInLaw: string;
            laws: {
                /** Names the filters on a phone — its button and its sheet — which narrow the list and the search alike. */
                filterLabel: string;
                /** The phone's filter button, `{count}` how many are set. */
                filterCount: string;
                /** What the pager under the list counts. */
                unit: string;
                /** The filters above the list, each with its "any" choice. */
                type: string;
                anyType: string;
                year: string;
                anyYear: string;
                watch: string;
                anyWatch: string;
                /** Filters chosen, and no law matches them. */
                noMatch: string;
                clearFilters: string;
                /** The delete dialog's choice, for an act a watch read in. */
                ignoreInWatches: string;
                ignoreInWatchesHint: string;
                /** Opens the dialog that finds an act on the portal. */
                add: string;
                /** No law read yet — says where to read one. */
                empty: string;
                failed: string;
                remove: string;
                removeTitle: string;
                removeDetail: string;
                /** Shown when the removal is dispatched: the law is deleted on the queue, not in the request. */
                removing: string;
                removed: string;
                /** The deletion job failed; the transaction rolled back whole, so the law is untouched. */
                removeFailed: string;
                removeRefused: string;
                /** Something else in the app was read from the law as a whole: a bond from the order that issued it. */
                removeReadFrom: string;
                open: string;
                /** `{number}` is the Monitorul Oficial issue. */
                journal: string;
                actDate: string;
                publishedOn: string;
                inForceFrom: string;
                /** `{read}` of `{listed}`. */
                consolidations: string;
                /** `{count}` that could not be read. */
                consolidationsFailed: string;
                /** What another part of the app flags beside a law, by its code; `{count}` how many. */
                flags: { bonds_skipped: string };
                /** The reading stopped on this side, not the portal's. */
                readingStopped: string;
                /** The consolidation in force now: the latest read. */
                currentVersion: string;
            };
            /** Searches of the portal kept and run again, each new act read as a law. */
            watches: {
                title: string;
                hint: string;
                empty: string;
                /** `{package}` is the package that declared it. */
                declaredBy: string;
                yours: string;
                someone: string;
                /** `{type}` the act type, `{year}` the first year searched. */
                scope: string;
                everyDay: string;
                /** `{days}` */
                everyDays: string;
                /** `{hours}` */
                everyHours: string;
                notRun: string;
                /** The button that opens the list, `{count}` watches. */
                open: string;
                runNow: string;
                running: string;
                /** A watch paused is not run now. */
                paused: string;
                /** `{date}` of its last run that read everything it found. */
                lastComplete: string;
                /** `{date}` of its next run. */
                nextRun: string;
                /** `{count}` laws it read in. */
                laws: string;
                /** What its last run did, each `{count}`; said only where it is not nothing, but the first two. */
                summary: {
                    found: string;
                    started: string;
                    known: string;
                    ignored: string;
                    waiting: string;
                    failed: string;
                    retries: string;
                };
                /** Why its last run's search stopped, by the server's code. */
                failure: Record<string, string>;
                /** The acts a person asked the watches to pass over. */
                ignoredTitle: string;
                ignoredHint: string;
                /** `{date}` it was ignored. */
                ignoredOn: string;
                allow: string;
                allowed: string;
                close: string;
                active: string;
                interval: string;
                remove: string;
                removeConfirm: string;
                removed: string;
                failed: string;
                /** In "Add a law": keeping the current search. */
                watch: string;
                watchHint: string;
                watchNeedsType: string;
                watched: string;
                tooMany: string;
                cancel: string;
            };
            /** Finding an act on legislatie.just.ro and reading it. */
            add: {
                title: string;
                hint: string;
                by: string;
                byTitle: string;
                byNumber: string;
                words: string;
                wordsPlaceholder: string;
                number: string;
                year: string;
                chooseYear: string;
                anyYear: string;
                search: string;
                close: string;
                none: string;
                /** `{date}` it came into force. */
                inForce: string;
                type: string;
                allTypes: string;
                /** Per act type as the portal files it — `HOTARARE`; one missing shows the key. */
                types: Record<string, string | undefined>;
                import: string;
                /** Asked beside the act, before anything starts. */
                confirm: string;
                confirmImport: string;
                cancel: string;
                imported: string;
                importing: string;
                /** `{type}` as the portal writes it. */
                unsupported: string;
                started: string;
                busy: string;
                /** "Import selected": its select-all, one act's box (`{title}`), its button (`{count}` ticked). */
                selectAll: string;
                select: string;
                importSelected: string;
                /** Asked before it starts; `{count}` acts. */
                confirmMany: string;
                /** More ticked than one import takes; `{max}` — `LEGISLATION_IMPORT_MAX_ACTS`. */
                tooMany: string;
                /** Said once they are queued; `{count}` queued, those already read passed over. */
                queued: string;
                /** An act an import queued that could not be read in. */
                failedRead: string;
                /** An act older than the laws read here; `{year}` the first year read. */
                tooOld: string;
                portalDown: string;
                /** The site's search page answered with its error page: nothing matched, or it failed. */
                searchRefused: string;
                /** The web service answered with a server error every time: the portal's own search is down. */
                searchDown: string;
                browserBusy: string;
                browserUnavailable: string;
                /** `{pages}` read so far, `{count}` acts found so far. */
                searching: string;
                stop: string;
                stopped: string;
                /** `{page}` the page that would not answer, `{reason}` why. */
                incomplete: string;
                /** Every page read: `{pages}` pages, `{count}` acts found. */
                done: string;
                /** `{count}` of the acts found already laws here — said only when there are any. */
                doneInLibrary: string;
                /** `{count}` times the portal was asked again — said only when it was. */
                doneRetries: string;
            };
            law: {
                /** A history stretch whose start is the portal note's day. */
                datedByNote: string;
                /** Why the last reading stopped on this installation's side, by `ReadingStop`; `{date}` when. */
                readingStopped: Record<string, string | undefined>;
                readingStoppedAt: string;
                readAgain: string;
                readAgainStarted: string;
                reader: string;
                /** `{period}` the consolidation shown applies in. */
                consolidatedOn: string;
                /** After a date: the consolidation still in force. */
                current: string;
                copyLink: string;
                linkCopied: string;
                copyArticleLink: string;
                versions: string;
                version: string;
                find: string;
                findPlaceholder: string;
                /** `{shown}` of `{total}` articles in the part shown. */
                findCount: string;
                findNone: string;
                contentsFilter: string;
                inThisPart: string;
                thisVersion: string;
                allVersions: string;
                sourceHint: string;
                openSource: string;
                /** The consolidation already on screen, in the versions panel. */
                shown: string;
                loadFailed: string;
                /** `{date}` that no consolidation covers. */
                noVersion: string;
                previousPart: string;
                nextPart: string;
                amended: string;
                /** `{count}` notes on a provision. */
                notes: string;
                notesHint: string;
                noteNoDate: string;
                /** `{type}`, `{number}`, `{date}`, `{journal}`, `{journalDate}`. */
                noteAct: string;
                /** Per kind of sentence: `{from}`, `{until}`, `{year}` as the kind gives them. */
                noteApplies: {
                    income_month_after_publication: string;
                    income_month: string;
                    income_year: string;
                    fiscal_year: string;
                    modified_fiscal_year: string;
                    quarter: string;
                    in_force: string;
                    in_force_on_publication: string;
                    from_date: string;
                    from_date_until: string;
                    until_date: string;
                    on_date: string;
                };
                history: string;
                historyTitle: string;
                historyHint: string;
                historyEmpty: string;
                historyFailed: string;
                /** `{from}`, and `{until}` when it has an end. */
                heldOpen: string;
                heldClosed: string;
                coverageGap: string;
                changes: string;
                firstVersion: string;
                close: string;
                consolidationsTitle: string;
                consolidationsHint: string;
                notRead: string;
                failed: string;
                /** `{count}` provisions. */
                sections: string;
                viewOn: string;
                onPortal: string;
                contentsTitle: string;
                /** `{first}` and `{last}`: the articles a heading spans. */
                contentsRange: string;
                contentsEmpty: string;
            };
        };
        spv: {
            revoke: string;
            delete: string;
            deleteTitle: string;
            deleteHint: string;
            deleteRuns: string;
            signedInUntil: string;
            revokeTitle: string;
            revokeHint: string;
            statusColumn: string;
            title: string;
            description: string;
            connections: string;
            connectionsHint: string;
            connect: string;
            connectTitle: string;
            connectHint: string;
            method: string;
            /** Keyed by `SpvAuthMethod`. */
            methods: Record<string, string>;
            username: string;
            noConnections: string;
            /** Keyed by `SpvConnectionStatus`. */
            statuses: Record<string, string>;
            lastSuccess: string;
            never: string;
            sync: string;
            signIn: string;
            signInTitle: string;
            credentialsStep: string;
            password: string;
            challengeStep: string;
            code: string;
            submit: string;
            cancel: string;
            /** The portal answered, and what it said was no — not a transport failure. */
            signInFailed: string;
            signedIn: string;
            /** `{count}` is substituted. */
            syncDone: string;
            syncFailed: string;
            certificateHint: string;
        };
        account: {
            title: string;
            description: string;
            notifications: {
                title: string;
                description: string;
                thisDevice: string;
                on: string;
                off: string;
                blocked: string;
                turnOn: string;
                turnOff: string;
                onHint: string;
                offHint: string;
                blockedHint: string;
                iosTitle: string;
                iosHint: string;
                unsupported: string;
                notConfigured: string;
                kinds: string;
                devices: string;
                lastUsed: string;
                never: string;
                remove: string;
                removed: string;
                sendTest: string;
                testSent: string;
                turnedOn: string;
                turnedOff: string;
                failed: string;
                loadFailed: string;
            };
            appearance: {
                title: string;
                description: string;
                theme: string;
                themeHint: string;
                light: string;
                dark: string;
                system: string;
                palette: string;
                paletteHint: string;
                language: string;
                languageHint: string;
            };
            stats: {
                signIn: string;
                signInSub: string;
                subjects: string;
                subjectsSub: string;
            };
        };
        verifyEmail: {
            /** The page title and the sentence under it. */
            title: string;
            subtitle: string;
            /**
             * Where a code will go, with the address substituted for `:destination`.
             *
             * Future tense on purpose: arriving at the screen sends nothing — a page that sent on
             * mount would send again on every refresh — so wording that claimed a code was already on
             * its way sent people looking for one that did not exist.
             */
            sentTo: string;
            codeLabel: string;
            codePlaceholder: string;
            submit: string;
            resend: string;
            resent: string;
            /** Shown when the setting is on, so the person understands why they cannot go on. */
            requiredNotice: string;
            /** Shown when it is off — verifying is offered, not demanded. */
            optionalNotice: string;
            /** No address on file, so nothing can be sent and there is no button to press. */
            undeliverable: string;
            verifiedTitle: string;
            verifiedBody: string;
            continueToApp: string;
            signOut: string;
            rateLimited: string;
            genericError: string;
        };
        settingsProfile: {
            retry: string;
            loadFailed: string;
            accountTitle: string;
            accountDescription: string;
            email: string;
            emailUnverified: string;
            status: string;
            roles: string;
            noRoles: string;
            created: string;
            /** Why names and CNP are not on this screen. */
            identityNotice: string;
            passwordTitle: string;
            passwordDescription: string;
            passwordNote: string;
            passwordRules: string;
            currentPassword: string;
            newPassword: string;
            confirmPassword: string;
            changePassword: string;
            saving: string;
            passwordChanged: string;
            /** `{count}` is substituted — the other sessions a password change signed out. */
            otherSessionsEnded: string;
            passwordFailed: string;
            passkeyOnly: string;
        };
        settingsSecurity: {
            loadFailed: string;
            factorsTitle: string;
            factorsDescription: string;
            passkeys: string;
            passkeysHint: string;
            totp: string;
            totpHint: string;
            recoveryCodes: string;
            recoveryCodesHint: string;
            registered: string;
            remaining: string;
            active: string;
            notSet: string;
            enrolNotice: string;
            sessionsTitle: string;
            sessionsDescription: string;
            sessionsNote: string;
            noSessions: string;
            thisDevice: string;
            unknownDevice: string;
            /** `{browser}` and `{platform}` are substituted. The server sends the two parts; this joins them. */
            deviceOn: string;
            revoke: string;
            revokeOthers: string;
            sessionRevoked: string;
            othersRevoked: string;
            revokeFailed: string;
            columns: { ip: string };
            stats: {
                mfa: string;
                mfaSub: string;
                on: string;
                off: string;
                sessions: string;
                sessionsSub: string;
            };
            addPasskey: string;
            enableTotp: string;
            regenerate: string;
            cancel: string;
            confirm: string;
            secret: string;
            secretHint: string;
            code: string;
            totpDialogTitle: string;
            totpDialogHint: string;
            totpEnabled: string;
            totpFailed: string;
            totpCodeRejected: string;
            passkeyAdded: string;
            passkeyFailed: string;
            codesTitle: string;
            codesHint: string;
            codesSaved: string;
            codesRegenerated: string;
            codesFailed: string;
            step1: string;
            step2: string;
            step3: string;
            recoveryCodesLocked: string;
            disable: string;
            disableTitle: string;
            disableHint: string;
            disableWarning: string;
            totpDisabled: string;
            totpDisableFailed: string;
            managePasskeys: string;
            passkeysDialogTitle: string;
            passkeysDialogHint: string;
            passkeyUnnamed: string;
            passkeySynced: string;
            passkeyAddedOn: string;
            passkeyLastUsed: string;
            passkeyNeverUsed: string;
            removePasskey: string;
            removePasskeyConfirm: string;
            passkeyRemoved: string;
            passkeyRemoveFailed: string;
            passkeysLoadFailed: string;
            close: string;
        };
        settingsSubjects: {
            /** A display preference: how totals are summed, never how a tax is computed. */
            displayCurrencySaved: string;
            displayCurrencyFailed: string;
            title: string;
            description: string;
            retry: string;
            loadFailed: string;
            empty: string;
            tableTitle: string;
            tableDescription: string;
            unit: string;
            edit: string;
            editTitle: string;
            editHint: string;
            unchanged: string;
            save: string;
            saved: string;
            saveFailed: string;
            reactivate: string;
            close: string;
            closeTitle: string;
            closeHint: string;
            statusChanged: string;
            statusFailed: string;
            /** Reset — the real wipe, as against {@link close} which only archives (ADR 0029). */
            reset: string;
            resetTitle: string;
            resetHint: string;
            /** The exact word the person types to unlock the wipe; the same in every language. */
            resetConfirmWord: string;
            resetConfirmHint: string;
            resetDone: string;
            resetFailed: string;
            types: Record<string, string | undefined>;
            roles: Record<string, string | undefined>;
            statuses: Record<string, string | undefined>;
            columns: { subject: string; type: string; role: string; status: string; currency: string; ai: string };
            stats: {
                total: string;
            };
            add: string;
            added: string;
            addFailed: string;
            addTitle: string;
            addHint: string;
            cancel: string;
            saving: string;
            privacyNote: string;
            fields: {
                displayName: string;
                displayNameHint: string;
                firstName: string;
                lastName: string;
                cnp: string;
                birthDate: string;
                birthDateHint: string;
                country: string;
                countyCode: string;
                countyPlaceholder: string;
                countyNone: string;
                locality: string;
                address: string;
            };
            checkFields: string;
            checkingCnp: string;
            continueLabel: string;
            idCard: {
                title: string;
                scanSubtitle: string;
                consent: string;
                dropTitle: string;
                choose: string;
                scanTag: string;
                uploading: string;
                reading: string;
                reviewTitle: string;
                reviewReady: string;
                reviewAction: string;
                scanAgain: string;
                readFailed: string;
                divider: string;
                manualTitle: string;
                manualSubtitle: string;
                manualHint: string;
                avatarLabel: string;
                avatarFailed: string;
                adjust: string;
                size: string;
            };
        };
        settingsPrivacy: {
            consentNotice: string;
            consentGranted: string;
            consentRevoked: string;
            consentFailed: string;
            alwaysOn: string;
            guaranteesTitle: string;
            guaranteesDescription: string;
            guarantees: {
                encryption: string;
                encryptionHint: string;
                localFirst: string;
                localFirstHint: string;
                audit: string;
                auditHint: string;
                logs: string;
                logsHint: string;
                redacted: string;
            };
        };
        adminSettings: {
            title: string;
            description: string;
            source: { database: string; inherited: string };
            save: string;
            saving: string;
            saved: string;
            reset: string;
            unsaved: string;
            testConnection: string;
            testing: string;
            testOk: string;
            testFailed: string;
            secretUnset: string;
            secretReplace: string;
            currencyAdd: string;
            currencyRemove: string;
            currencyNone: string;
            forbidden: string;
            loadFailed: string;
            retry: string;
            saveFailed: string;
            ai: {
                choose: string;
                docs: string;
                loadModels: string;
                loadingModels: string;
                modelsLoaded: string;
                modelsFailed: string;
                keyOptional: string;
                /** Under the key in the connection dialog, for a provider that needs one. */
                keyHint: string;
                testHint: string;
                /** The toast description for a failed test: the reason is in the log, not here. */
                failedHint: string;
                replaceKey: string;
                /** The button on the address field that opens the connection dialog. */
                changeConnection: string;
                connectionTitle: string;
                connectionHint: string;
                connectionSaved: string;
                /**
                 * Keyed by the `reason` codes `ModelListResult` returns — only the ones about this
                 * installation; everything that depends on what answered is `failed`. Indexed so an
                 * unrecognised code falls back rather than crashing the page.
                 */
                modelReasons: Record<string, string | undefined>;
                /** The grouped on/off capabilities a gateway either implements or does not. */
                capabilities: {
                    title: string;
                    hint: string;
                };
                /** The read-only "which model does each task use", and the button that checks them. */
                taskModels: {
                    title: string;
                    hint: string;
                    check: string;
                    checking: string;
                    /** The badge on a task with no model of its own. */
                    default: string;
                    /** The badge on an optional task left unconfigured, and the clear/off choice on an optional task's select. */
                    off: string;
                    /** The clear choice on an editable task's model select — inherit the base model. */
                    useDefault: string;
                    exists: string;
                    missing: string;
                    checkFailed: string;
                    /** Keyed by the task id each package declares (`AiTaskModels::declare()`). */
                    tasks: {
                        document_read: string;
                        statement_mapping: string;
                        statement_classification: string;
                        id_card: string;
                        law_reader: string;
                        law_second_reader: string;
                    };
                };
            };
            cancel: string;
            editLimits: string;
            editLimitsHint: string;
            limitsNote: string;
            /** Properties of the upload pipeline that are deliberately not configurable. */
            pipeline: {
                title: string;
                description: string;
                alwaysOn: string;
                antivirus: string;
                antivirusHint: string;
                nativeText: string;
                nativeTextHint: string;
                encryption: string;
                encryptionHint: string;
            };
            /** Live service status. Keyed by the component keys ProbeSystemHealth emits. */
            health: {
                title: string;
                description: string;
                allOperational: string;
                degraded: string;
                unavailable: string;
                unknown: string;
                healthy: string;
                unreachable: string;
                notConfigured: string;
                components: Record<string, string | undefined>;
            };
            groups: {
                ai: string;
                documents: string;
                sources: string;
                browser: string;
                legislation_portal: string;
                fx: string;
                spv: string;
                security: string;
                banks: string;
            };
            legend: { title: string; database: string; inherited: string; locked: string };
            lockedBadge: string;
            /** The Official sources card's folded section of addresses, which are almost never changed. */
            sourceAddresses: { title: string; hint: string };
            /** The Browser card: the engine and name every browser goes out as, and the proxy. */
            browserCard: {
                engine: string;
                engines: Record<'chromium' | 'firefox' | 'webkit', string>;
                /** By the list's own browser names: chrome, edge, opera, firefox, safari. */
                browsers: Record<string, string | undefined>;
                /** By the list's own system names: windows, macos, linux, chromeos, android, ios. */
                systems: Record<string, string | undefined>;
                change: string;
                identityTitle: string;
                identityHint: string;
                identitySaved: string;
                pickUserAgent: string;
                /** `{value}` is what was typed. */
                useTyped: string;
                typedGroup: string;
                /** `{date}` is the list's own date. */
                listDate: string;
                listEmpty: string;
                proxyTitle: string;
                proxyHint: string;
                proxyOn: string;
                proxyOff: string;
                proxyEnabled: string;
                proxyServer: string;
                proxyUsername: string;
                proxyPassword: string;
                proxyPasswordAgain: string;
                proxyPlaybooks: string;
                proxyNoPlaybook: string;
                proxySaved: string;
            };
            settingLabels: Record<string, string>;
            /** A `choice` setting's values, by setting key then stored value. */
            settingChoices: Record<string, Record<string, string> | undefined>;
            /** The Banks card: where logos are read from, and which banks still have none. */
            banks: {
                /** `{path}` is the logo folder. */
                naming: string;
                noFolder: string;
                refresh: string;
                refreshed: string;
                /** `{count}` is how many banks have no logo. */
                viewMissing: string;
                missingTitle: string;
                /** `{path}` is the logo folder. */
                missingHint: string;
                close: string;
                noFile: string;
                loadFailed: string;
            };
            groupHints: {
                ai: string;
                documents: string;
                sources: string;
                browser: string;
                legislation_portal: string;
                fx: string;
                spv: string;
                security: string;
                banks: string;
            };
            scheduler: {
                title: string;
                alive: string;
                stalled: string;
                never: string;
                /** "{seconds}s ago, limit {limit}s" — the staleness rule made visible. */
                age: string;
            };
            /** The four `Status` tones, named once so every panel labels them identically. */
            states: {
                ok: string;
                warn: string;
                bad: string;
                idle: string;
            };
            freshness: {
                title: string;
                description: string;
                labels: Record<string, string | undefined>;
                details: Record<string, string | undefined>;
                unknown: string;
            };
            sources: {
                title: string;
                description: string;
                /** Why this table has no switch — a correctness property, not a missing feature. */
                readOnlyNotice: string;
                columns: {
                    code: string;
                    tier: string;
                    url: string;
                    enabled: string;
                    priority: string;
                    state: string;
                };
                allowed: string;
                blocked: string;
                inUse: string;
                neverFetched: string;
            };
        };
        taxRules: {
            title: string;
            description: string;
            /** Per parameter code — `RO.CASS.RATE`; one missing shows the code. */
            names: Record<string, string | undefined>;
            /** `{count}` minimum wages, "6 / 12 / 24". */
            wages: string;
            /** A base between `{floor}` and `{cap}` minimum wages. */
            wagesRange: string;
            /** What the law says holds, or does not — an exemption. */
            yes: string;
            no: string;
            /** A period of `{count}` days. */
            days: string;
            /** `{from}`, and `{until}` when it has an end. */
            periodOpen: string;
            periodClosed: string;
            statuses: { CANDIDATE: string; APPROVED: string; REJECTED: string };
            /** Per check kind, its detail filled in by name — `{form_wage}`, `{year}`. */
            checks: Record<string, string | undefined>;
            /** Why a year holds no value, by `ParameterRead.outcome`; `{date}` it was read. */
            reads: Record<string, string | undefined>;
            /** The mark on a year no model could be asked for. */
            unread: string;
            overviewTitle: string;
            overviewHint: string;
            wageInForce: string;
            /** The right end of the wage's history: today. */
            wageHistory: string;
            rulesRead: string;
            yearsRead: string;
            waiting: string;
            /** The name of each tax, by its code, for the table it heads. */
            taxes: Record<string, string | undefined>;
            /** `{count}` rules a tax has. */
            rulesCount: string;
            /** What a dot, a dash and an empty cell mean. */
            legend: string;
            valuesTitle: string;
            parameter: string;
            /** Beside a value that has a warning to read. */
            look: string;
            empty: string;
            forbidden: string;
            failed: string;
            newYear: string;
            newYearHint: string;
            /** Every value read, decided or not, dropped for reading again. */
            dropAll: string;
            dropAllTitle: string;
            dropAllHint: string;
            dropped: string;
            year: string;
            propose: string;
            /** The `{year}` whose law is being read. */
            yearQueued: string;
            readFrom: string;
            /** Which `{model}` read the paragraph. */
            readBy: string;
            inLaw: string;
            inLawHint: string;
            openLaw: string;
            approveAll: string;
            approveAllHint: string;
            approveAllAction: string;
            approveAllNoParagraph: string;
            approveAllProgress: string;
            period: string;
            approve: string;
            reject: string;
            close: string;
            approved: string;
            rejected: string;
            /** Whether the engine's rule classes (the formulas) are recorded in the database. */
            sync: {
                title: string;
                help: string;
                /** `{registered}` / `{defined}` — the badge. */
                counts: string;
                /** `{count}` rules defined, all registered. */
                syncedBody: string;
                /** `{missing}` of `{defined}` rules not registered yet. */
                missingBody: string;
                import: string;
                /** `{count}` rule(s) just registered. */
                imported: string;
            };
        };
        adminUsers: {
            title: string;
            description: string;
            forbidden: string;
            loadFailed: string;
            retry: string;
            reset: string;
            /** Why the list is empty when the accounts are not, and the way back. */
            emptyHint: string;
            /** The same, when a search is typed: only a whole address can match. */
            emptyWholeEmail: string;
            clearFilters: string;
            empty: string;
            never: string;
            usersTitle: string;
            usersDescription: string;
            unit: string;
            loginAs: string;
            erase: string;
            erased: string;
            eraseFailed: string;
            eraseTitle: string;
            eraseHint: string;
            eraseAuditNote: string;
            loginAsTitle: string;
            loginAsHint: string;
            loginAsFailed: string;
            searchPlaceholder: string;
            allStatuses: string;
            mfaNone: string;
            mfaPasskeys: string;
            mfaTotp: string;
            members: string;
            edit: string;
            editTitle: string;
            editNotice: string;
            cancel: string;
            saving: string;
            saved: string;
            saveFailed: string;
            allRoles: string;
            noRole: string;
            newTitle: string;
            newHint: string;
            newSubmit: string;
            newDoneTitle: string;
            newDoneHint: string;
            newDone: string;
            newPassword: string;
            newPasswordHint: string;
            passwordCopied: string;
            newButton: string;
            noPermissions: string;
            systemRole: string;
            notEnforcedYet: string;
            matrixTitle: string;
            matrixDescription: string;
            matrixLegend: string;
            tabs: { users: string; roles: string; permissions: string };
            permissionGroups: Record<string, string | undefined>;
            statuses: Record<string, string | undefined>;
            roles: Record<string, string | undefined>;
            roleHints: Record<string, string | undefined>;
            columns: {
                user: string;
                role: string;
                permission: string;
                status: string;
                mfa: string;
                memberships: string;
                lastSeen: string;
            };
            stats: {
                users: string;
                admins: string;
                adminsSub: string;
                permissions: string;
                permissionsSub: string;
                mfa: string;
                mfaSub: string;
            };
        };
        adminOperations: {
            /** The screen's own heading and the line under it — in the register, the line is about its imports. */
            title: string;
            description: string;
            companiesDescription: string;
            forbidden: string;
            loadFailed: string;
            tasks: {
                title: string;
                description: string;
                columns: {
                    task: string;
                    schedule: string;
                    lastRun: string;
                    state: string;
                };
                manualOnly: string;
                paused: string;
                running: string;
                readOnly: string;
                writes: string;
                never: string;
                run: string;
                runTitle: string;
                runConfirm: string;
                /** Named so the dialog can say exactly what will execute. */
                runCommand: string;
                argumentLabel: Record<string, string | undefined>;
                argumentRange: string;
                argumentDateHint: string;
                argumentChoose: string;
                started: string;
                alreadyRunning: string;
                runFailed: string;
                enabled: string;
                enableFailed: string;
                names: Record<string, string | undefined>;
                descriptions: Record<string, string | undefined>;
                /** The run history, opened per task — the only place `task_runs` is listed. */
                details: string;
                detailsTitle: string;
                historyDescription: string;
                historyEmpty: string;
                historyFailed: string;
                unit: string;
                startedAt: string;
                trigger: string;
                duration: string;
                exitCode: string;
                output: string;
                noOutput: string;
                /** Shown in place of the output to an account that may read the tasks but not run them. */
                outputWithheld: string;
                statuses: Record<string, string | undefined>;
                triggers: Record<string, string | undefined>;
            };
            cancel: string;
        };
        /**
         * The queue, read from Horizon — a different population from `adminOperations`, which is
         * the six maintenance tasks. Neither ever contains the other.
         */
        /**
         * The company register (kern/companies): what it holds and how fresh each source is. Read-only —
         * running an import is a task on `adminOperations`.
         */
        companiesOverview: {
            title: string;
            description: string;
            forbidden: string;
            loadFailed: string;
            /** Keyed by the table names the status route reports. */
            tables: Record<string, string | undefined>;
            /** Keyed by the package's source names (`SourceName`). */
            sources: Record<string, string | undefined>;
            /** Keyed by the run ledger's statuses (`RunStatus`). */
            statuses: Record<string, string | undefined>;
            /** The one card the reference data's sources share. */
            referencesTitle: string;
            referencesDescription: string;
            sourcesHelp: string;
            empty: string;
            emptyHint: string;
            /** The latest run's facts, on each source's card. */
            never: string;
            sourcesTitle: string;
            columns: { source: string; lastImport: string; file: string; runs: string };
            /** `{count}`: rows the import wrote. */
            rowsWritten: string;
            original: string;
            evidence: string;
            /** `{count}`: files the source keeps. */
            filesButton: string;
            /** `{source}`: the source's name. */
            filesTitle: string;
            filesDescription: string;
            filesEmpty: string;
            filesFailed: string;
            filesUnit: string;
            /** Before the time a file was imported. */
            importedLabel: string;
            /** The file the record rests on now. */
            current: string;
            /** `{when}`: the date its publisher gave the file. */
            publishedOn: string;
            referenceTitle: string;
            referenceDescription: string;
            openTasks: string;
        };
        companiesSearch: {
            title: string;
            description: string;
            panelTitle: string;
            placeholder: string;
            submit: string;
            idleTitle: string;
            idleHint: string;
            none: string;
            failed: string;
            columns: {
                company: string;
                cui: string;
                status: string;
                place: string;
                caen: string;
            };
        };
        companyProfile: {
            title: string;
            back: string;
            missing: string;
            failed: string;
            cui: string;
            identity: string;
            regCom: string;
            legalForm: string;
            address: string;
            registeredAt: string;
            caen: string;
            turnover: string;
            turnoverIn: string;
            employees: string;
            contractsWon: string;
            courtCases: string;
            yes: string;
            no: string;
            taxTitle: string;
            taxNeverChecked: string;
            taxCheckedAt: string;
            taxNotFound: string;
            vatPayer: string;
            inactive: string;
            cashVat: string;
            splitVat: string;
            efactura: string;
            accountsTitle: string;
            accountsDescription: string;
            accountsNone: string;
            columns: {
                year: string;
                turnover: string;
                profit: string;
                equity: string;
                employees: string;
            };
            contractsTitle: string;
            contractsDescription: string;
            contractsNone: string;
        };
        companiesProcurement: {
            title: string;
            description: string;
            panelTitle: string;
            placeholder: string;
            allKinds: string;
            from: string;
            to: string;
            unit: string;
            failed: string;
            none: string;
            noneHint: string;
        };
        companiesAccess: {
            title: string;
            description: string;
            accountsTitle: string;
            accountsDescription: string;
            accountsNone: string;
            accountsNoneHint: string;
            accountNew: string;
            accountEdit: string;
            accountHint: string;
            accountName: string;
            accountNamePlaceholder: string;
            plansTitle: string;
            plansDescription: string;
            planNew: string;
            planEdit: string;
            planHint: string;
            planName: string;
            perMinute: string;
            perDay: string;
            keysPerAccount: string;
            emptyIsUnlimited: string;
            notWholeNumber: string;
            notAPrice: string;
            price: string;
            priceHint: string;
            unlimited: string;
            free: string;
            default: string;
            blocked: string;
            edit: string;
            delete: string;
            save: string;
            makeDefault: string;
            defaultChanged: string;
            planInUse: string;
            deletePlanTitle: string;
            deletePlanHint: string;
            columns: {
                account: string;
                plan: string;
                keys: string;
                today: string;
                window: string;
                accounts: string;
                actions: string;
            };
        };
        /** The key API described from its own routes (`companies/reference`). */
        companiesReference: {
            title: string;
            description: string;
            back: string;
            authHint: string;
            consoleTitle: string;
            key: string;
            keyPlaceholder: string;
            keyHint: string;
            endpoint: string;
            required: string;
            optional: string;
            pattern: string;
            notMatching: string;
            command: string;
            send: string;
            sending: string;
            unreachable: string;
            response: string;
            emptyBody: string;
            cut: string;
            milliseconds: string;
            retryAfter: string;
            tryIt: string;
            none: string;
            generated: string;
        };
        companiesAccount: {
            title: string;
            back: string;
            description: string;
            accountTitle: string;
            active: string;
            kinds: Record<string, string | undefined>;
            created: string;
            block: string;
            unblock: string;
            blockTitle: string;
            blockHint: string;
            deleteTitle: string;
            deleteHint: string;
            deleteType: string;
            keysTitle: string;
            keysDescription: string;
            keysNone: string;
            keysNoneHint: string;
            keyNew: string;
            keyNewHint: string;
            keyName: string;
            keyNamePlaceholder: string;
            keyCreate: string;
            keyDoneTitle: string;
            keyDoneHint: string;
            keyLabel: string;
            keyUsage: string;
            keyCopied: string;
            /** Under a figure: `{limit}` is the plan's limit, or the word for none. */
            ofLimit: string;
            keyLimitReached: string;
            usageTitle: string;
            /** `{days}`: the window's length. */
            usageDescription: string;
            usageNone: string;
            usageChart: string;
            requests: string;
            dailyLimit: string;
            keyDone: string;
            lastUsed: string;
            neverUsed: string;
            revoke: string;
            revokeTitle: string;
            revokeHint: string;
        };
        adminJobs: {
            /** The screen's own heading and the line under it. */
            title: string;
            description: string;
            forbidden: string;
            loadFailed: string;
            /** What an empty list means here, and the difference between empty and unanswered. */
            emptyHint: string;
            unavailableTitle: string;
            unavailable: string;
            queue: {
                pending: string;
                completed: string;
                failed: string;
                failedWindow: string;
                workers: string;
                longestWait: string;
                throughput: string;
                throughputSub: string;
                seconds: string;
            };
            listTitle: string;
            listDescription: string;
            unit: string;
            empty: string;
            /** Horizon's trim windows, stated rather than hidden: 60 minutes, 7 days for failures. */
            retentionNotice: string;
            /** Why a job's payload is never rendered — a design property, not a gap. */
            noPayloadNotice: string;
            /** Says where maintenance-task runs went, so nobody hunts for them in this list. */
            statusFilter: Record<string, string | undefined>;
            columns: {
                job: string;
                queue: string;
                status: string;
                when: string;
            };
            statuses: Record<string, string | undefined>;
            details: string;
            detailsTitle: string;
            connection: string;
            queuedAt: string;
            completedAt: string;
            failedAt: string;
            error: string;
            retriedPill: string;
            retry: string;
            discard: string;
            discardTitle: string;
            discardConfirm: string;
            retrySucceeded: string;
            discarded: string;
            actionFailed: string;
            cancel: string;
            confirm: string;
        };
        /** The audit trail, the queue and the task ledger — one screen, three tabs. */
        adminAudit: {
            /** The screen's own heading and the line under it. */
            title: string;
            description: string;
            forbidden: string;
            loadFailed: string;
            empty: string;
            reset: string;
            details: string;
            detailsTitle: string;
            tableTitle: string;
            tableDescription: string;
            unit: string;
            searchPlaceholder: string;
            allEvents: string;
            systemActor: string;
            platformScope: string;
            subject: string;
            chainTitle: string;
            chainKey: string;
            eventHash: string;
            previousHash: string;
            payloadHash: string;
            keyVersion: string;
            /** Why no request payload is shown — this is a design property, not a gap. */
            noPayloadNotice: string;
            /** Shown to a reader whose role reaches the account and system lines only. */
            taxpayerLinesHidden: string;
            ranges: Record<string, string | undefined>;
            columns: {
                time: string;
                event: string;
                resource: string;
                actor: string;
                sequence: string;
            };
            stats: {
                total: string;
                last24h: string;
                actors: string;
                actorsSub: string;
                integrity: string;
                integritySub: string;
                verified: string;
                broken: string;
            };
        };
    };
}
