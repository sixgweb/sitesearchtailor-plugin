<?php

namespace Sixgweb\SiteSearchTailor\Classes\Providers;

use Cms\Classes\Controller;
use October\Rain\Database\Collection;
use OFFLINE\SiteSearch\Classes\Result;
use System\Facades\System;
use Tailor\Classes\BlueprintIndexer;
use Tailor\Models\EntryRecord;

use Offline\SiteSearch\Classes\Providers\TailorResultsProvider as TailorResultsProviderBase;

class TailorResultsProvider extends TailorResultsProviderBase
{
    public function search()
    {
        if (!$this->isEnabled()) {
            //return $this;
        }

        if (!class_exists('System') || version_compare(System::VERSION, '3', '<')) {
            return $this;
        }

        $controller = Controller::getController() ?? new Controller();
        $sections = BlueprintIndexer::instance()->listSections();

        foreach ($sections as $section) {
            if (!$section->siteSearch) {
                continue;
            }

            $query = EntryRecord::inSection($section->handle);

            $blueprint = $query->getFieldsetDefinition();

            $fields = array_wrap($blueprint->getAllFields());
            $fields['title'] = [];

            $searchFields = $section->siteSearch['searchFields'] ?? [];
            foreach ($searchFields as $key => $field) {
                if (strpos($field, '.') !== false) {
                    $parts = explode('.', $field);
                    $index = array_shift($parts);
                    $searchFields[$index] = $parts;
                } else {
                    $searchFields[$field] = $field;
                }

                unset($searchFields[$key]);
            }

            $resultFields = $section->siteSearch['resultFields'] ?? [];

            // If no field matched, we want to return no results.
            $hasMatchingField = false;

            $query
                ->applyPublishedStatus()
                ->where(function ($q) use ($fields, $searchFields, &$hasMatchingField) {
                    foreach ($fields as $field => $_) {

                        if (!in_array($field, $searchFields, true) && !array_key_exists($field, $searchFields)) {
                            continue;
                        }

                        $hasMatchingField = true;

                        //$q->orWhere($field, 'like', "%{$this->query}%");
                        if (is_array($searchFields[$field])) {
                            foreach ($searchFields[$field] as $relationField) {
                                $q->orWhereHas($field, function ($q) use ($relationField) {
                                    $q->whereRaw("LOWER(content_value->'$.{$relationField}') like ?", ["%" . strtolower($this->query) . "%"]);
                                });
                            }
                        } else {
                            $q->orWhere($field, 'like', "%{$this->query}%");
                        }
                    }
                })
                ->when(!$hasMatchingField, fn($q) => $q->whereRaw("1 = 0"))
                ->get()
                ->each(function ($item) use ($section, $controller, $resultFields) {
                    $urlParams = collect($section->siteSearch['urlParams'] ?? [])
                        ->mapWithKeys(function ($param, $key) use ($item) {
                            $resolvedParam = $param;
                            if (starts_with($param, '$')) {
                                $resolvedParam = $item->{str_replace('$', '', $param)};
                            }

                            return [$key => $resolvedParam];
                        })
                        ->toArray();

                    $urlResolver = $section->siteSearch['urlResolver'] ?? '';
                    if ($urlResolver && is_callable($urlResolver)) {
                        $url = $urlResolver($controller, $item, $section);
                    } else {
                        $url = $controller->pageUrl(
                            $section->siteSearch['pageName'] ?? '',
                            $urlParams
                        );
                    }

                    $resultFieldTitle = array_get($resultFields, 'title', 'title');
                    $resultFieldText = array_get($resultFields, 'text', '');
                    $resultFieldUrl = array_get($resultFields, 'url', '');

                    $title = $item->{$resultFieldTitle};
                    $text = '';
                    $url = $resultFieldUrl ? $item->{$resultFieldUrl} : $url;

                    if ($resultFieldText) {
                        if (is_array($resultFieldText)) {
                            foreach ($resultFieldText as $field) {
                                $parts = explode('.', $field);
                                if (count($parts) > 1) {
                                    $relation = array_shift($parts);
                                    $text .= implode(' ', $item->{$relation}->lists($parts[0]));
                                } else {
                                    $text .= $item->{$parts[0]} . ' ';
                                }
                            }
                        } else {
                            $text = $item->{$resultFieldText};
                        }
                    }

                    $relevance = mb_stripos($title, $this->query) !== false ? 2 : 1;

                    $provider = $section->siteSearch['providerBadge'] ?? '';

                    $result = new Result($this->query, $relevance, $provider);
                    $result->setTitle($title);
                    $result->setText($text);
                    $result->setUrl($url);
                    $result->setModel($item);
                    $result->setMeta($item->attributesToArray());

                    if ($thumbFrom = ($section->siteSearch['thumbFrom'] ?? '')) {
                        $thumb = $item->{$thumbFrom};

                        if ($thumb instanceof Collection) {
                            $thumb = $thumb->first();
                        }

                        if (is_array($thumb) && count($thumb) > 0) {
                            $thumb = $thumb[0];
                        }

                        if ($thumb) {
                            $result->setThumb($thumb);
                        }
                    }

                    $this->addResult($result);
                });
        }

        return $this;
    }
}
