import '../css/app.css';
import React from 'react';
import ReactDOM from 'react-dom/client';
import RssDiscoverySuggestions from './components/discovery/RssDiscoverySuggestions';
import WatchDiscoverySuggestions from './components/discovery/WatchDiscoverySuggestions';
import DiscoveryHealthPanel from './components/discovery/DiscoveryHealthPanel';
import DiscoveryExplainabilityPanel from './components/discovery/DiscoveryExplainabilityPanel';
import DiscoveryOperationsOverviewPanel from './components/discovery/DiscoveryOperationsOverviewPanel';
import DiscoveryOperationsPrioritiesPanel from './components/discovery/DiscoveryOperationsPrioritiesPanel';
import DiscoveryOperationsDrilldownPanel from './components/discovery/DiscoveryOperationsDrilldownPanel';
import DiscoveryOperationsActionHintsPanel from './components/discovery/DiscoveryOperationsActionHintsPanel';
import DiscoveryOperationsReviewQueuePanel from './components/discovery/DiscoveryOperationsReviewQueuePanel';
import DiscoveryOperationsCommandCenterPanel from './components/discovery/DiscoveryOperationsCommandCenterPanel';
import RecommendationSignalsPanel from './components/discovery/RecommendationSignalsPanel';
import RecommendationEngineFoundationPanel from './components/discovery/RecommendationEngineFoundationPanel';
import RecommendationCandidatesPanel from './components/discovery/RecommendationCandidatesPanel';
import RecommendationOutputPanel from './components/discovery/RecommendationOutputPanel';
import RecommendationPreviewPanel from './components/discovery/RecommendationPreviewPanel';
import RecommendationTorrentsPanel from './components/discovery/RecommendationTorrentsPanel';
import RecommendationHealthPanel from './components/discovery/RecommendationHealthPanel';
import RecommendationExplainabilityPanel from './components/discovery/RecommendationExplainabilityPanel';

const rssDiscoverySuggestionsElement = document.querySelector<HTMLElement>('[data-rss-discovery-suggestions]');

if (rssDiscoverySuggestionsElement) {
  ReactDOM.createRoot(rssDiscoverySuggestionsElement).render(
    <React.StrictMode>
      <RssDiscoverySuggestions />
    </React.StrictMode>,
  );
}

const watchDiscoverySuggestionsElement = document.querySelector<HTMLElement>('[data-watch-discovery-suggestions]');

if (watchDiscoverySuggestionsElement) {
  ReactDOM.createRoot(watchDiscoverySuggestionsElement).render(
    <React.StrictMode>
      <WatchDiscoverySuggestions />
    </React.StrictMode>,
  );
}

const discoveryOperationsCommandCenterElement = document.querySelector<HTMLElement>('[data-discovery-operations-command-center]');

if (discoveryOperationsCommandCenterElement) {
  ReactDOM.createRoot(discoveryOperationsCommandCenterElement).render(
    <React.StrictMode>
      <DiscoveryOperationsCommandCenterPanel />
    </React.StrictMode>,
  );
}

const discoveryOperationsReviewQueueElement = document.querySelector<HTMLElement>('[data-discovery-operations-review-queue]');

if (discoveryOperationsReviewQueueElement) {
  ReactDOM.createRoot(discoveryOperationsReviewQueueElement).render(
    <React.StrictMode>
      <DiscoveryOperationsReviewQueuePanel />
    </React.StrictMode>,
  );
}

const discoveryOperationsPrioritiesElement = document.querySelector<HTMLElement>('[data-discovery-operations-priorities]');

if (discoveryOperationsPrioritiesElement) {
  ReactDOM.createRoot(discoveryOperationsPrioritiesElement).render(
    <React.StrictMode>
      <DiscoveryOperationsPrioritiesPanel />
    </React.StrictMode>,
  );
}

const discoveryOperationsActionHintsElement = document.querySelector<HTMLElement>('[data-discovery-operations-action-hints]');

if (discoveryOperationsActionHintsElement) {
  ReactDOM.createRoot(discoveryOperationsActionHintsElement).render(
    <React.StrictMode>
      <DiscoveryOperationsActionHintsPanel />
    </React.StrictMode>,
  );
}

const discoveryOperationsDrilldownElement = document.querySelector<HTMLElement>('[data-discovery-operations-drilldown]');

if (discoveryOperationsDrilldownElement) {
  ReactDOM.createRoot(discoveryOperationsDrilldownElement).render(
    <React.StrictMode>
      <DiscoveryOperationsDrilldownPanel />
    </React.StrictMode>,
  );
}

const discoveryOperationsOverviewElement = document.querySelector<HTMLElement>('[data-discovery-operations-overview]');

if (discoveryOperationsOverviewElement) {
  ReactDOM.createRoot(discoveryOperationsOverviewElement).render(
    <React.StrictMode>
      <DiscoveryOperationsOverviewPanel />
    </React.StrictMode>,
  );
}

const discoveryHealthElement = document.querySelector<HTMLElement>('[data-discovery-health]');

if (discoveryHealthElement) {
  ReactDOM.createRoot(discoveryHealthElement).render(
    <React.StrictMode>
      <DiscoveryHealthPanel />
    </React.StrictMode>,
  );
}

const discoveryExplainabilityElement = document.querySelector<HTMLElement>('[data-discovery-explainability]');

if (discoveryExplainabilityElement) {
  ReactDOM.createRoot(discoveryExplainabilityElement).render(
    <React.StrictMode>
      <DiscoveryExplainabilityPanel />
    </React.StrictMode>,
  );
}

const recommendationSignalsElement = document.querySelector<HTMLElement>('[data-recommendation-signals]');

if (recommendationSignalsElement) {
  ReactDOM.createRoot(recommendationSignalsElement).render(
    <React.StrictMode>
      <RecommendationSignalsPanel />
    </React.StrictMode>,
  );
}

const recommendationCandidatesElement = document.querySelector<HTMLElement>('[data-recommendation-candidates]');

if (recommendationCandidatesElement) {
  ReactDOM.createRoot(recommendationCandidatesElement).render(
    <React.StrictMode>
      <RecommendationCandidatesPanel />
    </React.StrictMode>,
  );
}

const recommendationOutputElement = document.querySelector<HTMLElement>('[data-recommendation-output]');

if (recommendationOutputElement) {
  ReactDOM.createRoot(recommendationOutputElement).render(
    <React.StrictMode>
      <RecommendationOutputPanel />
    </React.StrictMode>,
  );
}

const recommendationPreviewElement = document.querySelector<HTMLElement>('[data-recommendation-preview]');

if (recommendationPreviewElement) {
  ReactDOM.createRoot(recommendationPreviewElement).render(
    <React.StrictMode>
      <RecommendationPreviewPanel />
    </React.StrictMode>,
  );
}

const recommendationTorrentsElement = document.querySelector<HTMLElement>('[data-recommendation-torrents]');

if (recommendationTorrentsElement) {
  ReactDOM.createRoot(recommendationTorrentsElement).render(
    <React.StrictMode>
      <RecommendationTorrentsPanel />
    </React.StrictMode>,
  );
}

const recommendationHealthElement = document.querySelector<HTMLElement>('[data-recommendation-health]');

if (recommendationHealthElement) {
  ReactDOM.createRoot(recommendationHealthElement).render(
    <React.StrictMode>
      <RecommendationHealthPanel />
    </React.StrictMode>,
  );
}

const recommendationExplainabilityElement = document.querySelector<HTMLElement>('[data-recommendation-explainability]');

if (recommendationExplainabilityElement) {
  ReactDOM.createRoot(recommendationExplainabilityElement).render(
    <React.StrictMode>
      <RecommendationExplainabilityPanel />
    </React.StrictMode>,
  );
}

const recommendationEngineFoundationElement = document.querySelector<HTMLElement>('[data-recommendation-engine-foundation]');

if (recommendationEngineFoundationElement) {
  ReactDOM.createRoot(recommendationEngineFoundationElement).render(
    <React.StrictMode>
      <RecommendationEngineFoundationPanel />
    </React.StrictMode>,
  );
}
