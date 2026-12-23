/**
 * ---------------------------------------------------------------------
 *
 * GLPI - Gestionnaire Libre de Parc Informatique
 *
 * http://glpi-project.org
 *
 * @copyright 2015-2026 Teclib' and contributors.
 * @licence   https://www.gnu.org/licenses/gpl-3.0.html
 *
 * ---------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of GLPI.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * ---------------------------------------------------------------------
 */

/**
 * Maps the itemtypes and field names used by the tests to High-Level API routes
 * and schema properties.
 *
 * The API silently ignores properties that are not declared by a schema, so
 * fields that are not listed here are rejected instead of being sent.
 */

export type Fields = Record<string, unknown>;

export type Resource = {
    /** Collection path. May consume some of the fields (parent item). */
    path: (fields: Fields) => string;
    /** Test field name => schema property name. `null` drops the field. */
    fields: Record<string, string|null>;
};

const ITIL_TYPES = ['Ticket', 'Change', 'Problem'];
const ASSET_TYPES = ['Computer', 'Monitor', 'NetworkEquipment', 'Printer'];

/** Fields that have the same name on both sides */
function same(...names: string[]): Record<string, string> {
    return Object.fromEntries(names.map((name) => [name, name]));
}

function at(path: string, fields: Record<string, string|null>): Resource {
    return { path: () => path, fields };
}

/** Read a field that is part of the path and remove it from the body */
function take(fields: Fields, name: string): string {
    const value = fields[name];
    if (value === undefined) {
        throw new Error(`Field "${name}" is required to build the API path`);
    }
    delete fields[name];
    return String(value);
}

function typePath(itemtype: string): string {
    if (ITIL_TYPES.includes(itemtype)) {
        return `Assistance/${itemtype}`;
    }
    if (ASSET_TYPES.includes(itemtype)) {
        return `Assets/${itemtype}`;
    }
    throw new Error(`No High-Level API path for the parent type "${itemtype}"`);
}

function timeline(type: string): (fields: Fields) => string {
    return (fields) => `${typePath(take(fields, 'itemtype'))}/${take(fields, 'items_id')}/Timeline/${type}`;
}

const entity = { entities_id: 'entity' };
const recursive_entity = { ...entity, is_recursive: 'is_recursive' };
const asset_fields = {
    ...same('name', 'serial', 'otherserial'),
    ...entity,
    users_id: 'user',
    users_id_tech: 'user_tech',
};
const itil_fields = {
    ...same('name', 'content', 'urgency', 'impact', 'type', 'status'),
    ...entity,
};

export const RESOURCES: Record<string, Resource> = {
    AuthLDAP: at('Setup/LDAPDirectory', same('name', 'is_active', 'is_default')),
    Budget: at('Management/Budget', { ...same('name'), ...entity }),
    Calendar: at('Dropdowns/Calendar', { ...same('name'), ...entity }),
    Computer: at('Assets/Computer', asset_fields),
    Datacenter: at('Management/DataCenter', { ...same('name'), ...entity }),
    DeviceGraphicCard: at('Components/GraphicCard', { ...same('designation'), ...entity }),
    Document: at('Management/Document', { ...same('name'), ...entity }),
    // Entities have no recursivity of their own, the field has no effect.
    Entity: at('Administration/Entity', { ...same('name'), entities_id: 'parent', is_recursive: null }),
    Entity_KnowbaseItem: {
        path: (fields) => `Administration/Entity/${take(fields, 'entities_id')}/KBArticle`,
        fields: { knowbaseitems_id: 'kbarticle' },
    },
    Group: at('Administration/Group', {
        ...same('name'),
        ...entity,
        is_assign: 'maybe_assigned',
        is_watcher: 'maybe_observer',
        is_requester: 'maybe_requester',
        '2fa_enforced': 'mfa_enforced',
    }),
    Holiday: at('Dropdowns/CloseTime', {
        ...same('name', 'is_perpetual'),
        ...entity,
        begin_date: 'date_begin',
        end_date: 'date_end',
    }),
    ITILCategory: at('Dropdowns/ITILCategory', {
        ...same('name'),
        ...recursive_entity,
        itilcategories_id: 'parent',
        is_request: 'is_request_visible',
        is_incident: 'is_incident_visible',
        is_helpdeskvisible: 'is_helpdesk_visible',
        tickettemplates_id_incident: 'ticket_incident_template',
        tickettemplates_id_demand: 'ticket_request_template',
        changetemplates_id: 'change_template',
        problemtemplates_id: 'problem_template',
    }),
    ITILFollowup: { path: timeline('Followup'), fields: { ...same('content'), users_id: 'user' } },
    ITILSolution: { path: timeline('Solution'), fields: same('content') },
    ITILFollowupTemplate: at('Dropdowns/FollowupTemplate', { ...same('name', 'content'), ...recursive_entity }),
    ITILValidationTemplate: at('Dropdowns/ValidationTemplate', {
        ...same('name', 'content'),
        ...recursive_entity,
        validationsteps_id: 'approval_step',
    }),
    Infocom: {
        path: (fields) => `${typePath(take(fields, 'itemtype'))}/${take(fields, 'items_id')}/Infocom`,
        fields: { budgets_id: 'budget' },
    },
    KnowbaseItem: at('Knowledgebase/Article', {
        ...same('name', 'is_faq', 'is_recursive', 'description', 'show_in_service_catalog', 'illustration', 'is_pinned'),
        ...entity,
        answer: 'content',
        users_id: 'user',
        _parents: 'parents',
        begin_date: 'date_begin',
        end_date: 'date_end',
    }),
    KnowbaseItem_Comment: {
        path: (fields) => `Knowledgebase/Article/${take(fields, 'knowbaseitems_id')}/Comment`,
        fields: same('comment'),
    },
    KnowbaseItem_Item: {
        path: (fields) => `${typePath(take(fields, 'itemtype'))}/${take(fields, 'items_id')}/KBArticle`,
        fields: { knowbaseitems_id: 'kbarticle' },
    },
    Location: at('Dropdowns/Location', { ...same('name'), ...recursive_entity, locations_id: 'parent' }),
    Monitor: at('Assets/Monitor', asset_fields),
    NetworkEquipment: at('Assets/NetworkEquipment', { ...asset_fields, networkequipmentmodels_id: 'model' }),
    NetworkEquipmentModel: at('Dropdowns/NetworkEquipmentModel', same('name')),
    Notepad: {
        path: (fields) => `${take(fields, 'itemtype')}/${take(fields, 'items_id')}/Note`,
        fields: same('content', 'visible_from_ticket'),
    },
    Notification: at('Notifications/Notification', { ...same('name', 'itemtype', 'event', 'is_active'), ...entity }),
    NotificationTemplate: at('Notifications/NotificationTemplate', same('name', 'itemtype')),
    PendingReason: at('Assistance/PendingReason', { ...same('name', 'comment'), ...entity }),
    Printer: at('Assets/Printer', asset_fields),
    Problem: at('Assistance/Problem', itil_fields),
    Project: at('Project', { ...same('content'), ...entity }),
    ProjectTask: at('Project/Task', { ...same('name', 'content'), projects_id: 'project' }),
    Rack: at('Assets/Rack', { ...same('name', 'position'), ...entity, dcrooms_id: 'room' }),
    Reminder: at('Tools/Reminder', { ...same('name'), content: 'text', begin: 'date_begin', end: 'date_end' }),
    RequestType: at('Dropdowns/RequestType', { ...same('name', 'is_active'), is_ticketheader: 'is_visible_ticket' }),
    SLM: at('Setup/SLM', { ...same('name'), ...recursive_entity }),
    TaskTemplate: at('Dropdowns/TaskTemplate', {
        ...same('name', 'content'),
        ...recursive_entity,
        actiontime: 'duration',
    }),
    Ticket: at('Assistance/Ticket', itil_fields),
    TicketTask: {
        path: (fields) => `Assistance/Ticket/${take(fields, 'tickets_id')}/Timeline/Task`,
        fields: { ...same('content', 'state'), users_id: 'user', users_id_tech: 'user_tech', groups_id_tech: 'group_tech' },
    },
    User: at('Administration/User', {
        ...same('password', 'password2', 'realname'),
        name: 'username',
    }),
    ValidationStep: at('Dropdowns/ApprovalStep', {
        ...same('name'),
        minimal_required_validation_percent: 'min_required_approval_percent',
    }),
    Webhook: at('Setup/Webhook', { ...same('name', 'itemtype', 'event'), ...entity }),
};

export function getResource(itemtype: string): Resource {
    const resource = RESOURCES[itemtype];
    if (resource === undefined) {
        throw new Error(`"${itemtype}" has no High-Level API route mapped in HlapiResources.ts`);
    }
    return resource;
}

export function toProperties(itemtype: string, resource: Resource, fields: Fields): Fields {
    return Object.fromEntries(Object.entries(fields).flatMap(([name, value]) => {
        const property = resource.fields[name];
        if (property === undefined) {
            throw new Error(`Field "${name}" of "${itemtype}" is not writable through the High-Level API`);
        }
        return property === null ? [] : [[property, value]];
    }));
}
