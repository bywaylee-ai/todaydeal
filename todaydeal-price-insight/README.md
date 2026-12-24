# TodayDeal Price Insight (child 플러그인)

본체(todaydeal 0.17.0 이상)의 "가격 비교 · 판매 가능성" 패널(`TD_Market_Insight`)에 정밀 시세를 공급한다. 화면은 본체가 그리고, 이 플러그인은 데이터만 채운다. 설치: `todaydeal-price-insight` 폴더를 `wp-content/plugins/`에 올리고 활성화. 설정 → TodayDeal 시세.

## 본체와 연결
| 본체 지점 | 이 플러그인이 하는 일 |
|---|---|
| `todaydeal_market_run` (TD_Market_Collector::RUN_HOOK) | 본체 수집 대신 실행. 지원 모델이면 정밀 수집, 아니면 `TD_Market_Collector::run()` 그대로 호출 |
| `TD_Market_Insight::save_stats()` | `vn_used`·`kr_used`·`official`·`base_rate` 를 본체 형식으로 저장. 추가 키 `model`·`errors`는 본체가 무시 |
| `todaydeal_fx_rates` 필터 | 고정 환율 대신 open.er-api.com 일별 환율(12시간 캐시, 실패하면 본체 값) |

글 저장 시 대기열 등록과 하루 1회 갱신 일정은 본체 것을 그대로 쓴다.

## 수집
1. 상품명·제목에서 모델·용량 판별 (`includes/class-tdpi-matcher.php`, 현재 스마트폰 20개 모델 `data/models.json`).
2. 모델 단위로 소스 검색 (6시간 캐시, 같은 모델 글끼리 공유)
   | 소스 | 시장 | 상태 (2026-12-21 확인) |
   |---|---|---|
   | Chợ Tốt | `vn_used` | 정상, 2페이지(120건) |
   | 번개장터 | `kr_used` | 정상(검색 v8), 3페이지(180건), 광고 상품 제외 |
   | 한국 출시가 | `official` | 설정 화면에 직접 입력 |
   | Wildberries | `ru_ref` | 403 차단으로 꺼짐. 본체 패널은 러시아 행을 표시하지 않음 |
3. 같은 모델·용량만 남기고 액세서리·매입·고장·잠금폰 제외, 중고 거래글이면 새 제품 제외, 중앙값 50%~180% 밖 가격과 사분위 이상치 제외.
4. 7일 기준 판매율: Chợ Tốt 신규 매물을 기록해 두고 등록 7~9일째 다시 조회해 사라졌으면 "7일 안에 팔림"으로 본다(판매완료 표시가 없어 삭제도 포함됨). 같은 모델·용량의 시세 중간 가격대(±10%) 판정이 30건을 넘으면 그 비율을 `base_rate`로 넣는다. 그 전엔 본체 기본 50%.

## 테스트
```
php tests/test-matcher.php      # 수작업 예시 36건
php tests/eval-labeled.php      # 0단계 실제 제목 라벨(Claude 라벨, 사람 검수 전): 튜닝 200, 처음 보는 120
php tests/test-analyzer.php     # 요약 통계·base_rate
```
