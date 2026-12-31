/*
 * Mindful A11y extension for TYPO3 integrating accessibility tools into the backend.
 * Copyright (C) 2026  Mindful Markup, Felix Spittel
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 */

import { isObject, isStringMap } from '../../lib/guards.js';
import {
    recordKey,
    type StructureRecordMetadata,
    type StructureRecordRequest,
} from '../../lib/structure/enrichment.js';
import type { StructureAnalysisFailureCode } from '../../lib/structure/error.js';
import { StructureAnalysisError } from '../../lib/structure/error.js';
import { postJson } from '../backend-api.js';
import { RequestError } from '../request-error.js';

/** Must match MAX_RECORDS_PER_REQUEST in Classes/Controller/StructureAnalysisEnrichmentAjaxController.php. */
const MAX_RECORDS_PER_REQUEST = 200;

export interface StructureAnalysisTicket {
    url: string;
    requestId: string;
}

/** Authenticated backend API client for the structure analysis flow. */
export class StructureAnalysisApi {
    async issueTicket(
        pageId: number,
        languageId: number,
        options: { signal: AbortSignal },
    ): Promise<StructureAnalysisTicket> {
        const { signal } = options;
        const value = await this.post('mindfula11y_structure_ticket_issue', 'ticket', { pageId, languageId }, signal);
        if (!this.isTicket(value)) {
            throw new StructureAnalysisError('ticket', 'The backend returned an invalid structure analysis ticket.');
        }
        return value;
    }

    async fetchRecordMetadata(
        requests: StructureRecordRequest[],
        options: { signal: AbortSignal },
    ): Promise<Map<string, StructureRecordMetadata>> {
        const { signal } = options;
        const metadata = new Map<string, StructureRecordMetadata>();
        for (let offset = 0; offset < requests.length; offset += MAX_RECORDS_PER_REQUEST) {
            signal.throwIfAborted();
            const value = await this.post(
                'mindfula11y_structure_enrich',
                'enrich',
                { records: requests.slice(offset, offset + MAX_RECORDS_PER_REQUEST) },
                signal,
            );
            if (!this.isMetadataResponse(value)) {
                throw new StructureAnalysisError('enrich', 'The backend returned invalid structure editing metadata.');
            }
            for (const record of value.records) {
                metadata.set(recordKey(record), record);
            }
        }
        signal.throwIfAborted();
        return metadata;
    }

    /**
     * Posts to a registered AJAX route via the shared transport. A refusal the
     * backend explains (a RequestError with its localized reason) and an abort
     * pass through; every other failure — an unregistered route, a network
     * error, an unreadable response — is restated as this flow's typed failure
     * code, which the structure views can localize.
     */
    private async post(
        endpointKey: string,
        code: StructureAnalysisFailureCode,
        body: Record<string, unknown>,
        signal: AbortSignal,
    ): Promise<unknown> {
        try {
            return await postJson<unknown>(endpointKey, body, { signal });
        } catch (error) {
            if (error instanceof RequestError || signal.aborted) {
                throw error;
            }
            throw new StructureAnalysisError(code, `The request to the backend AJAX route "${endpointKey}" failed.`);
        }
    }

    private isTicket(value: unknown): value is StructureAnalysisTicket {
        if (!isObject(value)) {
            return false;
        }
        return (
            typeof value.url === 'string' &&
            /^https?:\/\//.test(value.url) &&
            typeof value.requestId === 'string' &&
            /^[a-f0-9]{32}$/.test(value.requestId)
        );
    }

    private isMetadataResponse(value: unknown): value is { records: StructureRecordMetadata[] } {
        if (!isObject(value) || !Array.isArray(value.records)) {
            return false;
        }
        return (
            value.records.length <= MAX_RECORDS_PER_REQUEST && value.records.every((record) => this.isMetadata(record))
        );
    }

    private isMetadata(value: unknown): value is StructureRecordMetadata {
        if (!isObject(value)) {
            return false;
        }
        return (
            typeof value.tableName === 'string' &&
            typeof value.columnName === 'string' &&
            typeof value.uid === 'number' &&
            Number.isInteger(value.uid) &&
            typeof value.editLink === 'string' &&
            typeof value.label === 'string' &&
            isStringMap(value.availableValues)
        );
    }
}
