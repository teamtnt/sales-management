export const CAMPAIGN_PALETTE = [
    { bg: '#e8f1fd', text: '#1d4ed8', border: '#c7ddfb', dot: '#3b82f6' }, // Blue
    { bg: '#f1ecfe', text: '#6d28d9', border: '#ddd0fc', dot: '#8b5cf6' }, // Violet
    { bg: '#e6f7f5', text: '#0f766e', border: '#bceae4', dot: '#14b8a6' }, // Teal
    { bg: '#fcebf2', text: '#be185d', border: '#f8cce0', dot: '#ec4899' }, // Rose
    { bg: '#ebeffe', text: '#3730a3', border: '#cfd8fc', dot: '#6366f1' }, // Indigo
    { bg: '#e6f4fe', text: '#0369a1', border: '#bde2fc', dot: '#0ea5e9' }, // Sky
    { bg: '#f8ebfc', text: '#a21caf', border: '#ecccf7', dot: '#c026d3' }, // Plum
    { bg: '#eef2f6', text: '#334155', border: '#d5dde8', dot: '#64748b' }, // Slate
];

export function getCampaignColor(campaignId, orderedCampaignIds = []) {
    const id = Number(campaignId);
    const idx = Array.isArray(orderedCampaignIds) ? orderedCampaignIds.indexOf(id) : -1;

    if (idx >= 0) {
        return CAMPAIGN_PALETTE[idx % CAMPAIGN_PALETTE.length];
    }

    return CAMPAIGN_PALETTE[Math.abs(id || 0) % CAMPAIGN_PALETTE.length];
}

export function getCampaignPillStyle(campaignId, orderedCampaignIds = []) {
    const c = getCampaignColor(campaignId, orderedCampaignIds);

    return {
        backgroundColor: c.bg,
        color: c.text,
        border: `1px solid ${c.border}`,
    };
}

export function getCampaignChipStyle(campaignId, orderedCampaignIds = []) {
    const c = getCampaignColor(campaignId, orderedCampaignIds);

    return {
        backgroundColor: c.dot,
        color: '#ffffff',
    };
}
